<?php

namespace Tests\Feature;

use App\Jobs\SendBroadcastChunk;
use App\Models\AccountRestriction;
use App\Models\Domain;
use App\Models\SendLog;
use App\Models\User;
use App\Services\SendCore;
use App\Services\SesClient;
use App\Services\SuppressionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * 2026-12-05: us-east-1 was restricted at 27.9% bounces while every customer
 * stayed under the old 1,000-send pause floor. These pin the new rules.
 */
class BounceProtectionTest extends TestCase
{
    use RefreshDatabase;

    protected function service(): SuppressionService
    {
        return new SuppressionService(new class extends SesClient
        {
            public function __construct() {}
        });
    }

    protected function logs(User $user, int $n, string $status, array $extra = []): array
    {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $ids[] = SendLog::create(['user_id' => $user->id, 'from_address' => 'a@kedai.com', 'to_address' => "r{$status}{$i}@x.com",
                'subject' => 's', 'channel' => 'api', 'status' => $status] + $extra)->id;
        }

        return $ids;
    }

    public function test_a_severe_bounce_rate_pauses_at_low_volume(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 100, 'delivered');
        $this->logs($user, 25, 'bounced', ['bounce_type' => 'Permanent']);

        $this->service()->evaluateReputation($user);

        // 25 of 125 = 20%: far over, on 20+ bounces, well under 200 sends.
        $this->assertTrue($user->fresh()->is_paused);
        $this->assertSame('window_bounce_rate_severe', $user->fresh()->paused_details['rule']);
    }

    public function test_few_bounces_at_a_high_rate_stay_a_review(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 40, 'delivered');
        $this->logs($user, 8, 'bounced', ['bounce_type' => 'Permanent']);

        $this->service()->evaluateReputation($user);

        // 8 of 48 = 16.7%, but under 10 bounces: not proof of a bad list yet.
        $this->assertFalse($user->fresh()->is_paused);
        $this->assertNotNull($user->openReview());
    }

    public function test_bounces_pause_over_5_percent_with_ten_hard_bounces(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 200, 'delivered');
        $this->logs($user, 13, 'bounced', ['bounce_type' => 'Permanent']);

        $this->service()->evaluateReputation($user);

        // 13 of 213 = 6.1% on 10+ hard bounces: used to need 1,000 sends.
        $this->assertTrue($user->fresh()->is_paused);
        $this->assertSame('window_bounce_rate_pause', $user->fresh()->paused_details['rule']);
    }

    public function test_complaints_still_need_1000_sends_to_pause(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 300, 'delivered');
        $this->logs($user, 2, 'complained');

        $this->service()->evaluateReputation($user);

        $this->assertFalse($user->fresh()->is_paused);
        $this->assertNotNull($user->openReview());
    }

    public function test_soft_bounces_never_trip_the_severe_rule(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 100, 'delivered');
        $this->logs($user, 40, 'bounced', ['bounce_type' => 'Transient']);

        $this->service()->evaluateReputation($user);

        $this->assertFalse($user->fresh()->is_paused);
    }

    protected function sendingBroadcast(User $user)
    {
        $domain = Domain::create([
            'user_id' => $user->id, 'domain' => 'example.com', 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
        $broadcast = $user->broadcasts()->create([
            'from_address' => 'news@example.com', 'subject' => 'Hello', 'html' => '<p>Hi</p>',
            'editor_mode' => 'rich', 'audience_type' => 'all',
        ]);
        $broadcast->forceFill(['status' => 'sending', 'domain_id' => $domain->id])->save();

        return $broadcast;
    }

    public function test_the_broadcast_breaker_stops_a_bad_list_and_opens_a_review(): void
    {
        $fake = new class extends SesClient
        {
            public array $sent = [];

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->sent[] = $to;

                return 'fake';
            }
        };
        $this->app->instance(SesClient::class, $fake);

        $user = User::factory()->create();
        $broadcast = $this->sendingBroadcast($user);
        $good = $this->logs($user, 100, 'delivered');
        $bad = $this->logs($user, 12, 'bounced', ['bounce_type' => 'Permanent']);
        foreach (array_merge($good, $bad) as $i => $id) {
            $broadcast->recipients()->create(['email' => "s{$i}@dest.com", 'status' => 'sent', 'send_log_id' => $id]);
        }
        $broadcast->recipients()->create(['email' => 'next@dest.com', 'status' => 'pending']);

        Log::spy();
        (new SendBroadcastChunk($broadcast->id))->handle(app(SendCore::class));

        // 12 of 112 = 10.7%, over the breaker's 8%.
        $this->assertCount(0, $fake->sent);
        $this->assertSame('failed', $broadcast->fresh()->status);
        $this->assertSame(1, $broadcast->recipients()->where('error', 'bounce_rate_too_high')->count());
        $review = $user->openReview();
        $this->assertSame('broadcast_bounce_rate', $review->details['rule']);

        // Account-wide rates (diluted by other traffic) must not close it.
        $this->logs($user, 2000, 'delivered');
        $this->service()->evaluateReputation($user->fresh());
        $this->assertNull($review->fresh()->lifted_at);
    }

    public function test_the_breaker_leaves_a_clean_broadcast_alone(): void
    {
        $user = User::factory()->create();
        $broadcast = $this->sendingBroadcast($user);
        foreach ($this->logs($user, 120, 'delivered') as $i => $id) {
            $broadcast->recipients()->create(['email' => "s{$i}@dest.com", 'status' => 'sent', 'send_log_id' => $id]);
        }

        (new SendBroadcastChunk($broadcast->id))->handle(app(SendCore::class));

        $this->assertSame('sent', $broadcast->fresh()->status);
        $this->assertSame(0, AccountRestriction::where('user_id', $user->id)->count());
    }

    public function test_the_region_check_warns_with_the_worst_senders(): void
    {
        config(['ses_regions.regions' => ['us-east-1' => ['label' => 'US', 'flag' => 'us', 'sns_topic_arn' => null]], 'services.ses.region' => 'us-east-1']);
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->logs($a, 60, 'delivered');
        $this->logs($a, 2, 'bounced', ['bounce_type' => 'Permanent']);
        $this->logs($b, 60, 'delivered');
        $this->logs($b, 6, 'bounced', ['bounce_type' => 'Permanent']);

        Log::spy();
        $this->artisan('platform:region-reputation')->assertSuccessful();

        // 8 of 128 = 6.25% for the region, though neither customer paused.
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($msg, $ctx) => str_contains($msg, 'us-east-1') && $ctx['worst'] === [$b->id => 6, $a->id => 2]);
    }
}
