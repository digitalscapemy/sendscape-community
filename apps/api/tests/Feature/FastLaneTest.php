<?php

namespace Tests\Feature;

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
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Fast lane: an operator-flagged account's sends are accepted at once as
 * `queued` and delivered by the `fastlane` workers, paced as bulk.
 */
class FastLaneTest extends TestCase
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

            public function __construct() {}

            public function forRegion(?string $region): static
            {
                return $this;
            }

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->calls[] = ['to' => $to];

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

    protected function user(bool $fastLane = true): User
    {
        $user = User::factory()->create(['daily_limit' => 1000, 'monthly_limit' => 10000]);
        Domain::create([
            'user_id' => $user->id,
            'domain' => 'example.com',
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ])->forceFill(['fast_lane_at' => $fastLane ? now() : null])->save();

        return $user;
    }

    protected function send(User $user): SendLog
    {
        return $this->core->send($user, [
            'from' => 'hello@example.com',
            'to' => ['a@dest.com'],
            'subject' => 'Hi',
            'html' => '<p>Hi</p>',
        ], channel: 'smtp');
    }

    public function test_fast_lane_send_is_queued_on_the_fastlane_queue_without_calling_ses(): void
    {
        $user = $this->user();

        $log = $this->send($user);

        $this->assertSame('queued', $log->status);
        $this->assertCount(0, $this->ses->calls, 'the request never waits on SES');
        $this->assertSame(RegionThrottle::BULK, DeferredSend::firstOrFail()->class);
        $this->assertSame(1, QuotaCounter::currentDayCount($user), 'quota is reserved at accept time');
        Queue::assertPushedOn(SendCore::FAST_LANE_QUEUE, DeliverDeferredSend::class);
    }

    public function test_the_fastlane_worker_delivers_it(): void
    {
        $log = $this->send($this->user());

        (new DeliverDeferredSend(DeferredSend::firstOrFail()->id))
            ->onQueue(SendCore::FAST_LANE_QUEUE)
            ->handle($this->core);

        $this->assertSame('accepted', $log->fresh()->status);
        $this->assertSame('msg-1', $log->fresh()->ses_message_id);
        $this->assertSame(0, DeferredSend::count());
        $this->assertSame(['email.sent'], $this->spy->events);
    }

    public function test_fast_lane_uses_the_bulk_share_of_the_region_rate(): void
    {
        // 2/s with a 50% transactional reserve leaves bulk 1/s.
        app(RegionConfig::class)->save($this->region, ['max_send_rate' => 2, 'transactional_reserve_percent' => 50]);
        $user = $this->user();
        $this->send($user);
        $this->send($user);
        [$first, $second] = DeferredSend::orderBy('id')->get()->all();

        // The throttle counts per wall-clock second: start both deliveries
        // at the top of a fresh second so they cannot straddle a boundary.
        usleep((int) ((1 - fmod(microtime(true), 1)) * 1_000_000) + 10_000);

        $this->assertNull($this->core->deliverDeferred($first), 'first fits in this second');
        $this->assertSame(RegionThrottle::retryAfter(RegionThrottle::RATE), $this->core->deliverDeferred($second), 'second waits: bulk share is full');
        $this->assertCount(1, $this->ses->calls);
    }

    public function test_fast_lane_waits_in_process_for_the_next_slot_instead_of_releasing(): void
    {
        // Same 1/s bulk share. A fast-lane worker blocks for the next second
        // rather than releasing the job back to the database, so the second
        // message is delivered within one call (bounded real wait, <= ~1s).
        app(RegionConfig::class)->save($this->region, ['max_send_rate' => 2, 'transactional_reserve_percent' => 50]);
        $user = $this->user();
        $this->send($user);
        $this->send($user);
        [$first, $second] = DeferredSend::orderBy('id')->get()->all();

        $this->assertNull($this->core->deliverDeferred($first));
        $this->assertNull($this->core->deliverDeferred($second, SendCore::FAST_LANE_WAIT_MS), 'second is delivered after waiting for the next second');
        $this->assertCount(2, $this->ses->calls);
        $this->assertSame(0, DeferredSend::count());
    }

    public function test_accounts_without_fast_lane_still_send_inline(): void
    {
        $log = $this->send($this->user(fastLane: false));

        $this->assertSame('accepted', $log->status);
        $this->assertCount(1, $this->ses->calls);
        Queue::assertNotPushed(DeliverDeferredSend::class);
    }

    public function test_only_a_superadmin_can_toggle_fast_lane_on_a_domain(): void
    {
        $customer = $this->user(fastLane: false);
        $domain = $customer->domains()->first();

        Sanctum::actingAs($customer);
        $this->postJson("/api/superadmin/users/{$customer->id}/domains/{$domain->id}/fast-lane", ['fast_lane' => true])->assertForbidden();

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->postJson("/api/superadmin/users/{$customer->id}/domains/{$domain->id}/fast-lane", ['fast_lane' => true])
            ->assertOk()
            ->assertJsonPath('data.id', $domain->id);
        $this->assertNotNull($domain->fresh()->fast_lane_at);

        $this->postJson("/api/superadmin/users/{$customer->id}/domains/{$domain->id}/fast-lane", ['fast_lane' => false])->assertOk();
        $this->assertNull($domain->fresh()->fast_lane_at);
    }
}
