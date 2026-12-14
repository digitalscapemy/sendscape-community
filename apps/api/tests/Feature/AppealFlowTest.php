<?php

namespace Tests\Feature;

use App\Mail\AppealDecided;
use App\Mail\AppealNeedsInfo;
use App\Mail\AppealReceived;
use App\Mail\AppealRepliedInternal;
use App\Mail\AppealSubmittedInternal;
use App\Models\AccountRestriction;
use App\Models\Appeal;
use App\Models\Membership;
use App\Models\User;
use App\Services\SuppressionService;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AppealFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function pausedUser(): array
    {
        $user = User::factory()->create();
        Membership::createOwner($user);
        app(SuppressionService::class)->pause($user, 'Complaint rate 0.3% exceeded limit.', 'reputation', ['rule' => 'window_complaint_rate', 'rate' => 0.3, 'limit' => 0.1, 'sent' => 900, 'complaints' => 3, 'window_hours' => 24]);

        return [$user->fresh(), AccountRestriction::where('user_id', $user->id)->sole()];
    }

    private function payload(AccountRestriction $r, array $over = []): array
    {
        return $over + [
            'restriction_id' => $r->id,
            'cause' => 'We imported an old 2019 list by mistake. It has been deleted and we now use double opt-in.',
            'remediation' => ['removed_bounced', 'double_opt_in'],
            'consent_evidence' => 'Sign-up form at acme.test/join with a confirmation email.',
            'accept_policy' => true,
        ];
    }

    public function test_a_paused_customer_submits_an_appeal_and_both_sides_are_notified(): void
    {
        [$user, $r] = $this->pausedUser();
        Sanctum::actingAs($user);

        $this->getJson('/api/appeals/eligibility')->assertOk()
            ->assertJsonPath('restriction.id', $r->id)
            ->assertJsonPath('blocker', null);

        $res = $this->postJson('/api/appeals', $this->payload($r))->assertCreated();

        $appeal = Appeal::sole();
        $this->assertMatchesRegularExpression('/^APL-[A-Z2-9]{6}$/', $appeal->reference);
        $this->assertSame('pending', $appeal->status);
        $this->assertSame('paused', $appeal->health_snapshot['status']);
        $res->assertJsonPath('data.reference', $appeal->reference);

        Mail::assertQueued(AppealReceived::class, fn ($m) => $m->hasTo($user->email));
        Mail::assertQueued(AppealSubmittedInternal::class, fn ($m) => $m->hasTo(config('mail.trust_inbox')));
    }

    public function test_validation_requires_an_explanation_steps_and_the_policy_box(): void
    {
        [$user, $r] = $this->pausedUser();
        Sanctum::actingAs($user);

        $this->postJson('/api/appeals', ['restriction_id' => $r->id, 'cause' => 'sorry'])
            ->assertStatus(422)->assertJsonValidationErrors(['cause', 'remediation', 'accept_policy']);
    }

    public function test_only_one_open_appeal_per_restriction(): void
    {
        [$user, $r] = $this->pausedUser();
        Sanctum::actingAs($user);

        $this->postJson('/api/appeals', $this->payload($r))->assertCreated();
        $this->postJson('/api/appeals', $this->payload($r))->assertStatus(422)->assertJsonPath('error', 'appeal_open');
    }

    public function test_nothing_to_appeal_without_a_restriction(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/appeals/eligibility')->assertOk()->assertJsonPath('blocker.code', 'no_restriction');
    }

    public function test_a_customer_cannot_appeal_another_accounts_restriction(): void
    {
        [, $r] = $this->pausedUser();
        $other = User::factory()->create();
        Sanctum::actingAs($other);

        $this->postJson('/api/appeals', $this->payload($r))->assertNotFound();
        $this->assertSame(0, Appeal::count());
    }

    public function test_a_viewer_on_the_team_can_read_but_not_appeal(): void
    {
        [$owner, $r] = $this->pausedUser();
        $viewer = User::factory()->create();
        (new Membership)->forceFill([
            'account_user_id' => $owner->id, 'member_user_id' => $viewer->id,
            'role' => Roles::VIEWER, 'status' => Membership::STATUS_ACTIVE, 'accepted_at' => now(),
        ])->save();
        Sanctum::actingAs($viewer);

        $this->withHeaders(['X-Sendscape-Account' => (string) $owner->id])->getJson('/api/health')->assertOk();
        $this->withHeaders(['X-Sendscape-Account' => (string) $owner->id])->postJson('/api/appeals', $this->payload($r))->assertForbidden();
    }

    public function test_approval_lifts_the_pause_applies_probation_and_mails_the_decision(): void
    {
        [$user, $r] = $this->pausedUser();
        Sanctum::actingAs($user);
        $this->postJson('/api/appeals', $this->payload($r))->assertCreated();
        $appeal = Appeal::sole();

        $admin = User::factory()->superadmin()->create();
        Sanctum::actingAs($admin);
        $this->postJson("/api/superadmin/appeals/{$appeal->id}/approve", [
            'reason' => 'Thanks for cleaning the list.',
            'probation' => ['daily_limit' => 200, 'days' => 14],
        ])->assertOk()->assertJsonPath('data.status', 'approved');

        $user->refresh();
        $this->assertFalse($user->is_paused);
        $this->assertTrue($user->onProbation());
        $this->assertSame(200, $user->probation_daily_limit);
        $this->assertLessThanOrEqual(200, $user->effectiveDailyLimit());

        $r->refresh();
        $this->assertNotNull($r->lifted_at);
        $this->assertSame($admin->id, $r->lifted_by);
        $this->assertSame("Appeal {$appeal->reference} approved", $r->lift_reason);

        Mail::assertQueued(AppealDecided::class, fn ($m) => $m->templateVars()['approved'] === '1' && $m->templateVars()['probation_limit'] === '200');
    }

    public function test_rejection_keeps_the_pause_and_starts_the_cooldown(): void
    {
        [$user, $r] = $this->pausedUser();
        Sanctum::actingAs($user);
        $this->postJson('/api/appeals', $this->payload($r))->assertCreated();
        $appeal = Appeal::sole();

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->postJson("/api/superadmin/appeals/{$appeal->id}/reject", ['reason' => 'No proof of consent was provided.'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');

        $this->assertTrue($user->fresh()->is_paused);
        Mail::assertQueued(AppealDecided::class, fn ($m) => $m->templateVars()['approved'] === '' && $m->templateVars()['can_retry'] === '1');

        Sanctum::actingAs($user);
        $this->postJson('/api/appeals', $this->payload($r))->assertStatus(422)->assertJsonPath('error', 'appeal_cooldown');

        $this->travel(8)->days();
        $this->postJson('/api/appeals', $this->payload($r))->assertCreated();
    }

    public function test_the_attempt_cap_holds(): void
    {
        config(['policies.appeals.max_per_restriction' => 1]);
        [$user, $r] = $this->pausedUser();
        Sanctum::actingAs($user);
        $this->postJson('/api/appeals', $this->payload($r))->assertCreated();

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->postJson('/api/superadmin/appeals/'.Appeal::sole()->id.'/reject', ['reason' => 'No proof of consent.'])->assertOk();

        $this->travel(30)->days();
        Sanctum::actingAs($user);
        $this->postJson('/api/appeals', $this->payload($r))->assertStatus(422)->assertJsonPath('error', 'appeal_limit');
    }

    public function test_request_info_and_customer_reply_round_trip(): void
    {
        [$user, $r] = $this->pausedUser();
        Sanctum::actingAs($user);
        $this->postJson('/api/appeals', $this->payload($r))->assertCreated();
        $appeal = Appeal::sole();

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->postJson("/api/superadmin/appeals/{$appeal->id}/request-info", ['message' => 'Where did the list come from?'])
            ->assertOk()->assertJsonPath('data.status', 'needs_info');
        Mail::assertQueued(AppealNeedsInfo::class, fn ($m) => $m->hasTo($user->email));

        Sanctum::actingAs($user);
        $this->postJson("/api/appeals/{$appeal->id}/messages", ['body' => 'Our own checkout opt-in.'])->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.messages.0.author', 'Sendscape Trust & Safety');

        // The operator hears about the customer's answer.
        Mail::assertQueued(AppealRepliedInternal::class, fn ($m) => $m->hasTo(config('mail.trust_inbox'))
            && $m->body === 'Our own checkout opt-in.'
            && $m->hasReplyTo($user->email));
    }

    public function test_the_trust_inbox_defaults_to_support_at_the_site_domain(): void
    {
        $this->assertStringStartsWith('support@', (string) config('mail.trust_inbox'));
    }

    public function test_a_suspended_customer_signs_in_to_limited_mode_and_can_appeal(): void
    {
        $user = User::factory()->create(['password' => 'password1234']);
        Membership::createOwner($user);
        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->postJson("/api/superadmin/users/{$user->id}/suspend", ['reason' => 'Phishing campaign.'])->assertOk();
        $r = AccountRestriction::where('user_id', $user->id)->sole();

        $token = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password1234'])
            ->assertOk()->assertJsonPath('user.is_suspended', true)->json('token');
        $this->app['auth']->forgetGuards();

        $auth = ['Authorization' => "Bearer {$token}"];
        $this->withHeaders($auth)->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.is_suspended', true);
        $this->withHeaders($auth)->getJson('/api/health')->assertOk()->assertJsonPath('data.status', 'suspended');
        // Everything else stays locked.
        $this->withHeaders($auth)->getJson('/api/overview')->assertForbidden()->assertJsonPath('error', 'account_suspended');
        $this->withHeaders($auth)->getJson('/api/domains')->assertForbidden();

        $this->withHeaders($auth)->postJson('/api/appeals', $this->payload($r))->assertCreated();

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->postJson('/api/superadmin/appeals/'.Appeal::sole()->id.'/approve', [])->assertOk();
        $this->assertFalse($user->fresh()->isSuspended());
    }

    public function test_the_superadmin_queue_and_review_bundle(): void
    {
        [$user, $r] = $this->pausedUser();
        Sanctum::actingAs($user);
        $this->postJson('/api/appeals', $this->payload($r))->assertCreated();
        $appeal = Appeal::sole();

        $this->getJson('/api/superadmin/appeals')->assertForbidden();

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->getJson('/api/superadmin/appeals')->assertOk()
            ->assertJsonPath('counts.open', 1)
            ->assertJsonPath('data.0.reference', $appeal->reference)
            ->assertJsonPath('data.0.account.email', $user->email);
        $this->getJson('/api/superadmin/appeals?q='.$appeal->reference)->assertJsonCount(1, 'data');
        $this->getJson('/api/superadmin/appeals/pending-count')->assertJsonPath('data.open', 1);

        $this->getJson("/api/superadmin/appeals/{$appeal->id}")->assertOk()
            ->assertJsonPath('data.account.reference', 'ACC-'.str_pad((string) $user->id, 6, '0', STR_PAD_LEFT))
            ->assertJsonPath('data.appeal.restriction.details.rule', 'window_complaint_rate')
            ->assertJsonPath('data.health_now.status', 'paused')
            ->assertJsonStructure(['data' => ['restrictions', 'previous_appeals', 'policy_acceptances', 'abuse_events', 'problem_recipient_domains']]);
    }
}
