<?php

namespace Tests\Feature;

use App\Exceptions\RegionBusy;
use App\Exceptions\SendRejected;
use App\Jobs\DeliverDeferredSend;
use App\Models\DeferredSend;
use App\Models\Domain;
use App\Models\QuotaCounter;
use App\Models\SendLog;
use App\Models\User;
use App\Services\RegionConfig;
use App\Services\RegionThrottle;
use App\Services\SendCore;
use App\Services\SesClient;
use App\Services\WebhookDispatcher;
use App\Support\SesRegions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Region pacing: sends over a region's SES rate / 24h quota are never
 * refused - they wait briefly, then are queued and delivered later.
 */
class RegionThrottleTest extends TestCase
{
    use RefreshDatabase;

    protected SendCore $core;

    protected SesClient $ses;

    protected WebhookDispatcher $spy;

    protected string $region;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->ses = new class extends SesClient
        {
            public array $calls = [];

            public bool $throw = false;

            public ?string $awsError = null;

            public int $attempts = 0;

            public function __construct() {}

            public function forRegion(?string $region): static
            {
                return $this;
            }

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->attempts++;
                if ($this->awsError !== null) {
                    throw new \Aws\Exception\AwsException($this->awsError, new \Aws\Command('SendEmail'), ['code' => 'TooManyRequestsException', 'message' => $this->awsError]);
                }
                if ($this->throw) {
                    throw new \RuntimeException('boom');
                }
                $this->calls[] = ['to' => $to, 'options' => $options, 'reply_to' => $replyTo, 'headers' => $headers];

                return 'msg-'.count($this->calls);
            }
        };
        $this->core = new SendCore($this->ses);
        $this->app->instance(SendCore::class, $this->core);

        $this->spy = new class extends WebhookDispatcher
        {
            public array $events = [];

            public function emit(string $event, User $user, array $data, ?string $dedupe = null): void
            {
                $this->events[] = $event;
            }
        };
        $this->app->instance(WebhookDispatcher::class, $this->spy);

        $this->region = SesRegions::default();
    }

    protected function limits(array $values): void
    {
        app(RegionConfig::class)->save($this->region, $values);
    }

    protected function user(): User
    {
        $user = User::factory()->create(['daily_limit' => 1000, 'monthly_limit' => 10000]);
        Domain::create([
            'user_id' => $user->id,
            'domain' => 'example.com',
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ]);

        return $user;
    }

    protected function send(User $user, array $over = []): SendLog
    {
        return $this->core->send($user, array_merge([
            'from' => 'hello@example.com',
            'to' => ['a@dest.com'],
            'subject' => 'Hi',
            'html' => '<p>Hi</p>',
        ], $over));
    }

    public function test_no_limits_means_no_pacing_and_no_counters(): void
    {
        $user = $this->user();

        $this->send($user);

        $this->assertCount(1, $this->ses->calls);
        $this->assertSame(0, app(RegionThrottle::class)->sentLast24h($this->region));
    }

    public function test_daily_quota_full_queues_instead_of_rejecting(): void
    {
        $this->limits(['max_24h_send' => 1]);
        $user = $this->user();

        $first = $this->send($user);
        $second = $this->send($user, ['to' => ['b@dest.com']]);

        $this->assertSame('accepted', $first->status);
        $this->assertSame('queued', $second->status, 'over the limit is accepted as queued, never rejected');
        $this->assertNull($second->error);
        $this->assertCount(1, $this->ses->calls);
        $this->assertSame(['email.sent'], $this->spy->events, 'no email.sent until it really leaves');
        $this->assertSame(1, DeferredSend::count());
        Queue::assertPushed(DeliverDeferredSend::class);
        // Quota is still reserved for the queued message.
        $this->assertSame(2, QuotaCounter::currentDayCount($user));
    }

    /** @return array<string, array{array<string, int>}> */
    public static function ourLimits(): array
    {
        return ['our count is behind' => [['max_24h_send' => 100]], 'no limit set' => [[]]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ourLimits')]
    public function test_ses_daily_quota_error_queues_and_is_delivered_later(array $limits): void
    {
        $this->limits($limits);
        $user = $this->user();
        $this->ses->awsError = 'Daily message quota exceeded.';

        $first = $this->send($user);
        $second = $this->send($user, ['to' => ['b@dest.com']]);

        $this->assertSame(['queued', 'queued'], [$first->status, $second->status]);
        $this->assertNull($first->error);
        $this->assertSame([], $this->spy->events, 'neither sent nor failed yet');
        $this->assertSame(1, $this->ses->attempts, 'the second send does not hit SES again');
        $this->assertSame(2, QuotaCounter::currentDayCount($user), 'quota stays reserved while it waits');
        $this->assertSame(0, app(RegionThrottle::class)->sentLast24h($this->region));

        // SES is tested again after the hold, and is still full.
        $this->travel(RegionThrottle::DAILY_FULL_SECONDS + 1)->seconds();
        $deferred = DeferredSend::where('send_log_id', $first->id)->firstOrFail();
        $this->assertSame(300, $this->core->deliverDeferred($deferred));
        $this->assertSame(2, $this->ses->attempts);
        $this->assertSame('queued', $first->fresh()->status, 'the claim went back');

        // Room again.
        $this->ses->awsError = null;
        $this->travel(RegionThrottle::DAILY_FULL_SECONDS + 1)->seconds();
        $this->assertNull($this->core->deliverDeferred($deferred->fresh()));
        $this->assertSame('accepted', $first->fresh()->status);
        $this->assertSame(['email.sent'], $this->spy->events);
        $this->assertSame(2, QuotaCounter::currentDayCount($user), 'charged once');
    }

    public function test_ses_daily_quota_error_on_a_broadcast_yields_or_queues(): void
    {
        $user = $this->user();
        $domain = Domain::firstOrFail();
        $payload = ['from' => 'hello@example.com', 'to' => 'a@dest.com', 'subject' => 'Hi', 'html' => '<p>Hi</p>'];
        $this->ses->awsError = 'Daily message quota exceeded.';

        try {
            $this->core->sendBroadcast($user, $domain, $payload, 'broadcast', yieldWhenBusy: true);
            $this->fail('expected RegionBusy');
        } catch (RegionBusy $e) {
            $this->assertSame(RegionThrottle::DAILY, $e->verdict);
        }
        $this->assertSame(0, SendLog::count(), 'the recipient stays pending, nothing is logged');

        $this->travel(RegionThrottle::DAILY_FULL_SECONDS + 1)->seconds();
        $this->assertSame('queued', $this->core->sendBroadcast($user, $domain, $payload, 'automation')->status);
        $this->assertSame(2, $this->ses->attempts);
    }

    public function test_other_ses_throttling_errors_still_fail_with_a_refund(): void
    {
        $user = $this->user();
        $this->ses->awsError = 'Maximum sending rate exceeded.';

        try {
            $this->send($user);
            $this->fail('expected provider_error');
        } catch (SendRejected $e) {
            $this->assertSame('provider_error', $e->reason);
        }
        $this->assertSame(0, QuotaCounter::currentDayCount($user));
        $this->assertNull(app(RegionThrottle::class)->attempt($this->region, 1), 'the region is not held');
    }

    public function test_quota_text_echoed_from_a_message_does_not_count(): void
    {
        $make = fn (string $code, string $message) => new \Aws\Exception\AwsException("{$code}: {$message}", new \Aws\Command('SendEmail'), ['code' => $code, 'message' => $message]);

        $this->assertTrue(SendCore::isDailyQuotaExceeded($make('TooManyRequestsException', 'Daily message quota exceeded.')));
        $this->assertFalse(SendCore::isDailyQuotaExceeded($make('BadRequestException', 'Daily message quota exceeded.')));
        $this->assertFalse(SendCore::isDailyQuotaExceeded($make('TooManyRequestsException', "Bad header 'Daily message quota exceeded'")));
        $this->assertFalse(SendCore::isDailyQuotaExceeded(new \RuntimeException('Daily message quota exceeded.')));
    }

    public function test_queued_message_is_delivered_once_there_is_room(): void
    {
        $this->limits(['max_24h_send' => 1]);
        $user = $this->user();
        $this->send($user);
        $queued = $this->send($user, [
            'to' => ['b@dest.com'],
            'cc' => ['c@dest.com'],
            'attachments' => [['filename' => 'a.txt', 'content' => base64_encode('hello')]],
        ]);
        $deferred = DeferredSend::firstOrFail();

        // Still full: try again later.
        $this->assertSame(RegionThrottle::retryAfter(RegionThrottle::DAILY), $this->core->deliverDeferred($deferred));
        $this->assertSame('queued', $queued->fresh()->status);

        // Operator raises the quota.
        $this->limits(['max_24h_send' => 100]);
        $this->assertNull($this->core->deliverDeferred($deferred->fresh()));

        $log = $queued->fresh();
        $this->assertSame('accepted', $log->status);
        $this->assertSame('msg-2', $log->ses_message_id);
        $this->assertSame(['b@dest.com'], $this->ses->calls[1]['to']);
        $this->assertSame(['c@dest.com'], $this->ses->calls[1]['options']['cc']);
        $this->assertSame('hello', $this->ses->calls[1]['options']['attachments'][0]['content'], 'attachment bytes survive the round trip');
        $this->assertSame(0, DeferredSend::count());
        $this->assertSame(['email.sent', 'email.sent'], $this->spy->events);
    }

    public function test_queued_message_of_a_paused_account_is_rejected_and_refunded(): void
    {
        $this->limits(['max_24h_send' => 1]);
        $user = $this->user();
        $this->send($user);
        $queued = $this->send($user, ['to' => ['b@dest.com']]);

        $user->forceFill(['is_paused' => true])->save();
        $this->limits(['max_24h_send' => 100]);
        $this->core->deliverDeferred(DeferredSend::firstOrFail());

        $this->assertSame('rejected', $queued->fresh()->status);
        $this->assertSame(1, QuotaCounter::currentDayCount($user), 'the queued unit was refunded');
        $this->assertContains('email.failed', $this->spy->events);
        $this->assertCount(1, $this->ses->calls);
    }

    public function test_expired_queued_message_fails_with_refund(): void
    {
        $this->limits(['max_24h_send' => 1]);
        $user = $this->user();
        $this->send($user);
        $queued = $this->send($user, ['to' => ['b@dest.com']]);

        $this->core->expireDeferred(DeferredSend::firstOrFail());

        $this->assertSame('failed', $queued->fresh()->status);
        $this->assertSame(SendCore::DEFER_EXPIRED_LOG, $queued->fresh()->error);
        $this->assertSame(1, QuotaCounter::currentDayCount($user));
        $this->assertSame(0, DeferredSend::count());
    }

    public function test_provider_failure_on_replay_records_failed_on_the_same_row(): void
    {
        $this->limits(['max_24h_send' => 1]);
        $user = $this->user();
        $this->send($user);
        $queued = $this->send($user, ['to' => ['b@dest.com']]);
        $this->limits(['max_24h_send' => 100]);
        $this->ses->throw = true;

        $this->assertNull($this->core->deliverDeferred(DeferredSend::firstOrFail()));

        $this->assertSame('failed', $queued->fresh()->status);
        $this->assertSame(1, SendLog::where('to_address', 'b@dest.com')->count(), 'no second row');
        $this->assertSame(0, DeferredSend::count());
    }

    public function test_rate_limit_waits_then_queues(): void
    {
        $this->limits(['max_send_rate' => 1]);
        $user = $this->user();

        // Fill this second and the next ones by hand so the wait cannot win.
        $throttle = app(RegionThrottle::class);
        $this->assertNull($throttle->attempt($this->region, 1));
        $this->assertSame(RegionThrottle::RATE, $throttle->attempt($this->region, 1));
    }

    public function test_bulk_traffic_leaves_the_transactional_reserve(): void
    {
        $this->limits(['max_24h_send' => 10, 'transactional_reserve_percent' => 20]);
        $throttle = app(RegionThrottle::class);

        for ($i = 0; $i < 8; $i++) {
            $this->assertNull($throttle->attempt($this->region, 1, RegionThrottle::BULK));
        }
        $this->assertSame(RegionThrottle::DAILY, $throttle->attempt($this->region, 1, RegionThrottle::BULK), 'bulk stops at 80%');
        $this->assertNull($throttle->attempt($this->region, 1, RegionThrottle::TRANSACTIONAL), 'transactional still has room');
    }

    public function test_broadcast_yields_and_others_queue_when_busy(): void
    {
        $this->limits(['max_24h_send' => 1, 'transactional_reserve_percent' => 0]);
        $user = $this->user();
        $domain = $user->domains()->first();
        $payload = ['from' => 'news@example.com', 'to' => 'x@dest.com', 'subject' => 'S', 'html' => '<p>x</p>'];

        $this->core->sendBroadcast($user, $domain, $payload, 'broadcast', yieldWhenBusy: true);

        try {
            $this->core->sendBroadcast($user, $domain, ['to' => 'y@dest.com'] + $payload, 'broadcast', yieldWhenBusy: true);
            $this->fail('expected RegionBusy');
        } catch (RegionBusy $e) {
            $this->assertSame(RegionThrottle::DAILY, $e->verdict);
        }
        $this->assertSame(0, SendLog::where('to_address', 'y@dest.com')->count(), 'a yield writes nothing');

        $auto = $this->core->sendBroadcast($user, $domain, ['to' => 'z@dest.com'] + $payload, 'automation');
        $this->assertSame('queued', $auto->status);
        $this->assertFalse(DeferredSend::firstOrFail()->quota_reserved);
    }

    public function test_superadmin_can_set_region_limits(): void
    {
        $admin = User::factory()->superadmin()->create();

        $this->actingAs($admin)->patchJson("/api/superadmin/regions/{$this->region}", [
            'cost_per_1000_usd' => 0.1,
            'max_send_rate' => 14,
            'max_24h_send' => 50000,
            'transactional_reserve_percent' => 15,
        ])->assertOk();

        $row = collect($this->actingAs($admin)->getJson('/api/superadmin/regions')->assertOk()->json('data'))
            ->firstWhere('id', $this->region);
        $this->assertSame(14, $row['max_send_rate']);
        $this->assertSame(50000, $row['max_24h_send']);
        $this->assertEquals(0.1, $row['cost_per_1000_usd']);
        $this->assertSame(['rate' => 11, 'daily' => 42500], $row['bulk_limits']);

        $this->actingAs($admin)->patchJson('/api/superadmin/regions/mars-1', ['max_send_rate' => 1])->assertNotFound();
        $this->actingAs(User::factory()->create())->getJson('/api/superadmin/regions')->assertForbidden();
    }
}
