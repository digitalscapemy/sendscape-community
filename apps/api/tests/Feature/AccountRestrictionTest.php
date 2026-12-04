<?php

namespace Tests\Feature;

use App\Mail\AccountPaused;
use App\Mail\AccountResumed;
use App\Mail\AccountSuspended;
use App\Models\AccountRestriction;
use App\Models\Broadcast;
use App\Models\SendLog;
use App\Models\User;
use App\Observers\RestrictionObserver;
use App\Services\AccountHealth;
use App\Services\SuppressionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Every pause/suspension, whatever rail caused it, opens a restriction row
 * and emails the customer ONCE with the reason and the appeal link.
 */
class AccountRestrictionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function seedLogs(User $user, string $status, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            SendLog::create([
                'user_id' => $user->id, 'from_address' => 'hi@acme.test', 'to_address' => "d{$i}{$status}@x.test",
                'subject' => 'Hi', 'channel' => 'api', 'status' => $status,
            ]);
        }
    }

    private function assertOneMailWithAppealLink(string $class, User $user, AccountRestriction $r): void
    {
        Mail::assertQueued($class, 1);
        Mail::assertQueued($class, function ($mail) use ($user, $r) {
            $vars = $mail->templateVars();

            return $mail->hasTo($user->email)
                && str_contains($vars['appeal_url'], '/user/appeals/new?restriction='.$r->id)
                && $vars['explanation'] !== ''
                && str_contains($mail->render(), 'Submit an appeal');
        });
    }

    public function test_the_reputation_kill_switch_opens_a_restriction_and_mails_the_reason(): void
    {
        $user = User::factory()->create();
        $this->seedLogs($user, 'accepted', 1000);
        $this->seedLogs($user, 'complained', 5);

        app(SuppressionService::class)->evaluateReputation($user);

        $r = AccountRestriction::where('user_id', $user->id)->sole();
        $this->assertSame('pause', $r->type);
        $this->assertSame('reputation', $r->source);
        $this->assertNull($r->lifted_at);
        $this->assertNotNull($r->health_snapshot);
        $this->assertNotEmpty($r->presentPublic()['metrics']);

        $this->assertOneMailWithAppealLink(AccountPaused::class, $user, $r);
    }

    public function test_an_operator_pause_now_emails_the_customer(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->postJson("/api/superadmin/users/{$user->id}/pause", ['reason' => 'Sending to a purchased list.'])->assertOk();

        $r = AccountRestriction::where('user_id', $user->id)->sole();
        $this->assertSame('manual', $r->source);
        $this->assertSame('Sending to a purchased list.', $r->reason);
        $this->assertOneMailWithAppealLink(AccountPaused::class, $user, $r);
    }

    public function test_an_operator_suspension_opens_a_suspend_row_and_mails_it(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->postJson("/api/superadmin/users/{$user->id}/suspend", ['reason' => 'Phishing campaign.'])->assertOk();

        $r = AccountRestriction::where('user_id', $user->id)->sole();
        $this->assertSame('suspend', $r->type);
        $this->assertOneMailWithAppealLink(AccountSuspended::class, $user, $r);
    }

    public function test_the_ses_tenant_rail_is_covered_without_touching_it(): void
    {
        $user = User::factory()->create();

        // SendCore's ses_tenant branch is just this save.
        $user->forceFill(User::pauseAttributes('AWS paused the tenant.', 'ses_tenant', ['rule' => 'ses_sending_paused']))->save();

        $this->assertSame('ses_tenant', AccountRestriction::where('user_id', $user->id)->sole()->source);
        Mail::assertQueued(AccountPaused::class, 1);
    }

    public function test_pausing_an_already_paused_account_records_and_mails_nothing_more(): void
    {
        $user = User::factory()->create();
        app(SuppressionService::class)->pause($user, 'First.');
        app(SuppressionService::class)->pause($user->fresh(), 'Second.');

        $this->assertSame(1, AccountRestriction::where('user_id', $user->id)->count());
        Mail::assertQueued(AccountPaused::class, 1);
    }

    public function test_unpausing_closes_the_row_with_who_and_why(): void
    {
        $user = User::factory()->create();
        app(SuppressionService::class)->pause($user, 'First.');
        $admin = User::factory()->superadmin()->create();
        Sanctum::actingAs($admin);

        $this->postJson("/api/superadmin/users/{$user->id}/unpause")->assertOk();

        $r = AccountRestriction::where('user_id', $user->id)->sole();
        $this->assertNotNull($r->lifted_at);
        $this->assertSame($admin->id, $r->lifted_by);
        $this->assertSame('Lifted by Trust & Safety', $r->lift_reason);
    }

    public function test_an_operator_unpause_mails_sending_restored_once(): void
    {
        $user = User::factory()->create();
        app(SuppressionService::class)->pause($user, 'First.');
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->postJson("/api/superadmin/users/{$user->id}/unpause")->assertOk();
        $this->postJson("/api/superadmin/users/{$user->id}/unpause")->assertOk();

        Mail::assertQueued(AccountResumed::class, 1);
        Mail::assertQueued(AccountResumed::class, function (AccountResumed $mail) use ($user) {
            return $mail->hasTo($user->email)
                && $mail->templateVars()['stopped_broadcasts'] === ''
                && str_contains($mail->render(), 'You can send again');
        });
    }

    public function test_the_restored_mail_counts_broadcasts_the_pause_stopped(): void
    {
        $user = User::factory()->create();
        app(SuppressionService::class)->pause($user, 'First.');
        $b = new Broadcast;
        $b->forceFill([
            'user_id' => $user->id, 'subject' => 'Hi', 'from_address' => 'hi@example.com',
            'html' => '<p>x</p>', 'status' => 'failed',
            'error' => 'Sending stopped: Sending is paused on this account.',
        ])->save();
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->postJson("/api/superadmin/users/{$user->id}/unpause")->assertOk();

        Mail::assertQueued(AccountResumed::class, function (AccountResumed $mail) {
            return $mail->templateVars()['stopped_broadcasts'] === '1'
                && str_contains($mail->render(), 'Review broadcasts');
        });
    }

    public function test_an_approved_appeal_does_not_also_send_the_restored_mail(): void
    {
        $user = User::factory()->create();
        app(SuppressionService::class)->pause($user, 'First.');

        RestrictionObserver::liftingBecause('Appeal X approved', fn () => $user->forceFill(User::unpauseAttributes())->save(), notify: false);

        Mail::assertNotQueued(AccountResumed::class);
    }

    public function test_account_deletion_opens_no_restriction_and_sends_nothing(): void
    {
        $user = User::factory()->create();
        $user->forceFill(User::pauseAttributes('Account deleted by the customer.', 'account_deleted'))->save();

        $this->assertSame(0, AccountRestriction::count());
        Mail::assertNothingQueued();
    }

    public function test_the_health_page_reports_metrics_headroom_and_the_open_restriction(): void
    {
        $user = User::factory()->create();
        $this->seedLogs($user, 'delivered', 40);
        $this->seedLogs($user, 'complained', 1);
        Sanctum::actingAs($user);

        $res = $this->getJson('/api/health')->assertOk();
        $window = collect($res->json('data.metrics'))->firstWhere('key', 'complaint_rate_window');

        $this->assertTrue($window['evaluated']);
        $this->assertSame(1, $window['count']);
        $this->assertSame(41, $window['sample']);
        // 1 complaint in 41 is over 0.1%, but the floor is 2 complaints: one more pauses.
        $this->assertSame(1, $window['remaining_before_pause']);
        $this->assertSame('at_risk', $res->json('data.status'));
        $this->assertNull($res->json('data.restriction'));

        app(SuppressionService::class)->pause($user, 'Test.');
        $this->getJson('/api/health')->assertJsonPath('data.status', 'paused')
            ->assertJsonPath('data.restriction.type', 'pause');
    }

    public function test_below_the_minimum_volume_a_rate_is_not_evaluated(): void
    {
        $user = User::factory()->create();
        $this->seedLogs($user, 'delivered', 5);
        $this->seedLogs($user, 'bounced', 3);

        $m = collect(app(AccountHealth::class)->report($user)['metrics'])->firstWhere('key', 'bounce_rate_window');

        $this->assertFalse($m['evaluated']);
        $this->assertSame('healthy', $m['status']);
        $this->assertNull($m['remaining_before_pause']);
    }

    public function test_probation_caps_the_daily_limit_until_it_ends(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['daily_limit' => 1000, 'probation_daily_limit' => 200, 'probation_until' => now()->addDays(3)])->save();
        $this->assertSame(200, $user->fresh()->effectiveDailyLimit());

        $user->forceFill(['probation_until' => now()->subMinute()])->save();
        $this->assertSame(1000, $user->fresh()->effectiveDailyLimit());
    }
}
