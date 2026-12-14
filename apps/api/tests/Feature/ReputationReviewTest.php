<?php

namespace Tests\Feature;

use App\Mail\AccountPaused;
use App\Mail\AccountUnderReview;
use App\Models\AccountRestriction;
use App\Models\SendLog;
use App\Models\User;
use App\Services\SuppressionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Warning -> review -> pause (Resend's model, 2026-11-16). Over the published
 * limit an account goes UNDER REVIEW and keeps sending; only AWS's limits on
 * 1,000+ sends pause it automatically. Evidence from before a lift never
 * counts again.
 */
class ReputationReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function logs(User $user, string $status, int $n, array $extra = []): void
    {
        $now = now();
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $rows[] = [
                'user_id' => $user->id, 'from_address' => 'hi@acme.test', 'to_address' => uniqid("d{$i}").'@x.test',
                'subject' => 'Hi', 'channel' => 'api', 'status' => $status,
                'created_at' => $now, 'updated_at' => $now,
            ] + $extra;
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            SendLog::insert($chunk);
        }
    }

    private function evaluate(User $user): void
    {
        app(SuppressionService::class)->evaluateReputation($user->fresh());
    }

    /** The production case of 2026-11-16: 344 sent, 4 complaints in a day. */
    public function test_four_complaints_on_344_sends_opens_a_review_and_keeps_sending(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 'delivered', 340);
        $this->logs($user, 'complained', 4);

        $this->evaluate($user);

        $this->assertFalse($user->fresh()->is_paused);
        $review = $user->openReview();
        $this->assertNotNull($review);
        $this->assertSame(AccountRestriction::REVIEW, $review->type);
        $this->assertSame('window_complaint_rate_review', $review->details['rule']);
        $this->assertSame(0.08, $review->details['limit']);
        Mail::assertQueued(AccountUnderReview::class, 1);
        Mail::assertNotQueued(AccountPaused::class);
    }

    /** 1.7% on 5 complaints is far over the limit: no waiting for 1,000 sends. */
    public function test_a_severe_complaint_rate_pauses_at_low_volume(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 'delivered', 290);
        $this->logs($user, 'complained', 5);

        $this->evaluate($user);

        $this->assertTrue($user->fresh()->is_paused);
        $pause = AccountRestriction::where('user_id', $user->id)->where('type', AccountRestriction::PAUSE)->first();
        $this->assertSame('window_complaint_rate_severe', $pause->details['rule']);
        Mail::assertQueued(AccountPaused::class);
    }

    /** 25% hard bounces on 100 sends: a dead list, pauses at the low evidence floor. */
    public function test_a_severe_hard_bounce_rate_pauses_at_low_volume(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 'delivered', 75);
        $this->logs($user, 'bounced', 25);

        $this->evaluate($user);

        $this->assertTrue($user->fresh()->is_paused);
        $pause = AccountRestriction::where('user_id', $user->id)->where('type', AccountRestriction::PAUSE)->first();
        $this->assertSame('window_bounce_rate_severe', $pause->details['rule']);
        Mail::assertQueued(AccountPaused::class);
    }

    /** 5% hard bounces with 50 bounces: AWS's own limit, paused by us first. */
    public function test_the_aws_bounce_limit_with_fifty_bounces_pauses(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 'delivered', 950);
        $this->logs($user, 'bounced', 50);

        $this->evaluate($user);

        $this->assertTrue($user->fresh()->is_paused);
        $pause = AccountRestriction::where('user_id', $user->id)->where('type', AccountRestriction::PAUSE)->first();
        $this->assertSame('window_bounce_rate_pause', $pause->details['rule']);
    }

    /** 4.5% is under AWS's limit: a review at most, never a pause. */
    public function test_a_bounce_rate_under_the_aws_limit_never_pauses(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 'delivered', 955);
        $this->logs($user, 'bounced', 45);

        $this->evaluate($user);

        $this->assertFalse($user->fresh()->is_paused);
        $this->assertNotNull($user->openReview());
    }

    /** About 6% but only 9 hard bounces: a list problem needs more than a few typos. */
    public function test_a_high_rate_below_the_bounce_count_floor_stays_a_review(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 'delivered', 141);
        $this->logs($user, 'bounced', 9);

        $this->evaluate($user);

        $this->assertFalse($user->fresh()->is_paused);
        $this->assertNotNull($user->openReview());
    }

    /** Soft (Transient) bounces are a full inbox, not a list problem: they never pause. */
    public function test_soft_bounces_never_trigger_the_pause(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 'delivered', 40);
        $this->logs($user, 'bounced', 60, ['bounce_type' => 'Transient']);

        $this->evaluate($user);

        $this->assertFalse($user->fresh()->is_paused);
    }

    public function test_four_complaints_even_at_a_high_rate_stay_a_review(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 'delivered', 96);
        $this->logs($user, 'complained', 4);

        $this->evaluate($user);

        $this->assertFalse($user->fresh()->is_paused);
        $this->assertNotNull($user->openReview());
    }

    public function test_a_review_is_opened_once(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 'delivered', 126);
        $this->logs($user, 'complained', 2);

        $this->evaluate($user);
        $this->evaluate($user);

        $this->assertSame(1, AccountRestriction::where('user_id', $user->id)->count());
        Mail::assertQueued(AccountUnderReview::class, 1);
    }

    public function test_aws_limits_on_real_volume_still_pause_automatically(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 'delivered', 2000);
        $this->logs($user, 'complained', 3);

        $this->evaluate($user);

        // 3 of 2,003 = 0.15% > 0.1% on 1,000+ sends.
        $this->assertTrue($user->fresh()->is_paused);
        $this->assertSame('window_complaint_rate', $user->fresh()->paused_details['rule']);
    }

    public function test_exactly_the_aws_limit_is_a_review_not_a_pause(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 'delivered', 1998);
        $this->logs($user, 'complained', 2);

        $this->evaluate($user);

        // 2 of 2,000 = 0.1%: not over AWS's limit, but over 0.08%.
        $this->assertFalse($user->fresh()->is_paused);
        $this->assertNotNull($user->openReview());
    }

    public function test_a_lifted_pause_is_not_re_tripped_by_the_same_complaints(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 'delivered', 1000);
        $this->logs($user, 'complained', 5);
        $this->evaluate($user);
        $this->assertTrue($user->fresh()->is_paused);

        $this->travel(5)->minutes();
        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->postJson("/api/superadmin/users/{$user->id}/unpause")->assertOk();

        // A delivery event for an old message runs the rules again.
        $this->travel(1)->minutes();
        $this->evaluate($user);
        $this->assertFalse($user->fresh()->is_paused, 'paused again for the evidence that was just reviewed');
        $this->assertNull($user->openReview());

        // New complaints after the lift still count.
        $this->logs($user, 'delivered', 1000);
        $this->logs($user, 'complained', 3);
        $this->evaluate($user);
        $this->assertTrue($user->fresh()->is_paused);
    }

    public function test_an_operator_closes_a_review_and_the_same_evidence_does_not_reopen_it(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 'delivered', 340);
        $this->logs($user, 'complained', 4);
        $this->evaluate($user);
        $this->assertNotNull($user->openReview());

        $this->travel(1)->minutes();
        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->postJson("/api/superadmin/users/{$user->id}/close-review", ['note' => 'Transactional only, looked fine.'])
            ->assertOk()
            ->assertJsonPath('data.under_review', false);
        $this->postJson("/api/superadmin/users/{$user->id}/close-review")->assertNotFound();

        $this->travel(1)->minutes();
        $this->evaluate($user);
        $this->assertNull($user->openReview());
        Mail::assertQueued(AccountUnderReview::class, 1);
        $this->assertDatabaseHas('security_events', ['user_id' => $user->id, 'event' => 'admin.review_closed']);
    }

    public function test_a_review_closes_itself_when_the_rate_recovers(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 'delivered', 95);
        $this->logs($user, 'bounced', 5, ['bounce_type' => 'Permanent']);
        $this->evaluate($user);
        $this->assertNotNull($user->openReview(), '5% of 100 opens a review');

        $this->logs($user, 'delivered', 200);
        $this->evaluate($user);

        $this->assertNull($user->openReview(), '5 of 300 = 1.7% closes it');
        $this->assertSame('Rates back under the limit', AccountRestriction::where('user_id', $user->id)->sole()->lift_reason);
    }

    public function test_a_pause_supersedes_an_open_review(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 'delivered', 340);
        $this->logs($user, 'complained', 4);
        $this->evaluate($user);

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->postJson("/api/superadmin/users/{$user->id}/pause", ['reason' => 'Purchased list.'])->assertOk();

        $this->assertNull($user->openReview());
        $this->assertSame('Escalated to a pause', AccountRestriction::where('user_id', $user->id)
            ->where('type', AccountRestriction::REVIEW)->sole()->lift_reason);
    }

    public function test_the_customer_sees_the_review_but_cannot_appeal_it(): void
    {
        $user = User::factory()->create();
        $this->logs($user, 'delivered', 340);
        $this->logs($user, 'complained', 4);
        $this->evaluate($user);

        Sanctum::actingAs($user);
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('data.status', 'under_review')
            ->assertJsonPath('data.restriction.type', 'review')
            ->assertJsonPath('data.restriction.appealable', false);

        $this->getJson('/api/appeals/eligibility')
            ->assertOk()
            ->assertJsonPath('blocker.code', 'no_restriction');
    }

    public function test_the_superadmin_review_filter_lists_only_open_reviews(): void
    {
        $reviewed = User::factory()->create();
        $this->logs($reviewed, 'delivered', 340);
        $this->logs($reviewed, 'complained', 4);
        $this->evaluate($reviewed);
        User::factory()->create();

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $rows = $this->getJson('/api/superadmin/users?status=review')->assertOk()->json('data');

        $this->assertSame([$reviewed->id], array_column($rows, 'id'));
        $this->assertTrue($rows[0]['under_review']);
        $this->getJson("/api/superadmin/users/{$reviewed->id}")
            ->assertOk()
            ->assertJsonPath('data.review.details.rule', 'window_complaint_rate_review');
    }
}
