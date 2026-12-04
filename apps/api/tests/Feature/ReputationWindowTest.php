<?php

namespace Tests\Feature;

use App\Models\SecurityEvent;
use App\Models\SendLog;
use App\Models\User;
use App\Services\SesClient;
use App\Services\SuppressionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReputationWindowTest extends TestCase
{
    use RefreshDatabase;

    protected function service(): SuppressionService
    {
        return new SuppressionService(new class extends SesClient
        {
            public function __construct() {}
        });
    }

    protected function logs(User $user, int $n, string $status, $at = null, array $extra = []): void
    {
        for ($i = 0; $i < $n; $i++) {
            $log = SendLog::create(['user_id' => $user->id, 'from_address' => 'a@kedai.com', 'to_address' => "r{$status}{$i}@x.com",
                'subject' => 's', 'channel' => 'api', 'status' => $status] + $extra);
            if ($at) {
                $log->forceFill(['created_at' => $at])->save();
            }
        }
    }

    public function test_a_burst_of_bounces_in_the_last_day_opens_a_review_before_lifetime_volume(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 30, 'delivered');
        $this->logs($user, 4, 'bounced', null, ['bounce_type' => 'Permanent']);

        $this->service()->evaluateReputation($user);

        // 4 of 34 = 11.8%: over the limit, but far too few sends to pause.
        $this->assertFalse($user->fresh()->is_paused);
        $review = $user->openReview();
        $this->assertNotNull($review);
        $this->assertSame('window_bounce_rate_review', $review->details['rule']);
        $this->assertStringContainsString('last 24 hours', $review->reason);
    }

    public function test_a_bounce_burst_on_real_volume_still_pauses(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 1000, 'delivered');
        $this->logs($user, 60, 'bounced', null, ['bounce_type' => 'Permanent']);

        $this->service()->evaluateReputation($user);

        // 60 of 1,060 = 5.7%: over AWS's 5% on 1,000+ sends.
        $this->assertTrue($user->fresh()->is_paused);
        $this->assertSame('window_bounce_rate', $user->fresh()->paused_details['rule']);
    }

    public function test_old_bounces_outside_the_window_do_not_count_toward_it(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 4, 'bounced', now()->subDays(3), ['bounce_type' => 'Permanent']);
        $this->logs($user, 200, 'delivered');

        $this->service()->evaluateReputation($user);

        $this->assertFalse($user->fresh()->is_paused);
    }

    public function test_small_volume_with_two_bounces_is_not_paused(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 30, 'delivered');
        $this->logs($user, 2, 'bounced', null, ['bounce_type' => 'Permanent']);

        $this->service()->evaluateReputation($user);

        $this->assertFalse($user->fresh()->is_paused);
    }

    public function test_one_complaint_pauses_a_flagged_account(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 3, 'delivered');
        $this->logs($user, 1, 'complained');
        SecurityEvent::forceCreate(['user_id' => $user->id, 'event' => 'abuse.flagged', 'actor_type' => 'system', 'created_at' => now()]);

        $this->service()->evaluateReputation($user);

        $this->assertTrue($user->fresh()->is_paused);
    }
}
