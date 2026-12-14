<?php

namespace Tests\Feature;

use App\Mail\AccountPaused;
use App\Mail\AccountResumed;
use App\Models\AccountRestriction;
use App\Models\SendLog;
use App\Models\SendLogEvent;
use App\Models\User;
use App\Services\AppealService;
use App\Services\AutoResume;
use App\Services\SecurityLog;
use App\Services\SuppressionService;
use App\Support\SuspensionCategories;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Owner policy 2026-11-20: 24h auto-resume x3, probation, 30-clean-day reset, suspend on the 4th. */
class AutoResumeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function user(string $plan = 'starter'): User
    {
        $user = User::factory()->create();
        $user->forceFill(['plan' => $plan, 'daily_limit' => 5000])->save();

        return $user->fresh();
    }

    private function pause(User $user, string $rule = 'window_complaint_rate', string $source = 'reputation'): User
    {
        app(SuppressionService::class)->pause($user, 'Complaint rate too high.', $source, ['rule' => $rule]);

        return $user->fresh();
    }

    /** A lifted reputation pause $daysAgo days ago, as history for the strike streak. */
    private function pastPause(User $user, int $daysAgo): void
    {
        $r = new AccountRestriction;
        $r->forceFill([
            'user_id' => $user->id, 'type' => 'pause', 'source' => 'reputation', 'reason' => 'old',
            'details' => ['rule' => 'window_complaint_rate'],
            'started_at' => now()->subDays($daysAgo), 'lifted_at' => now()->subDays($daysAgo)->addDay(),
        ])->save();
    }

    private function complaintNow(User $user): void
    {
        $log = SendLog::create([
            'user_id' => $user->id, 'from_address' => 'hi@acme.test', 'to_address' => uniqid().'@x.test',
            'subject' => 'Hi', 'channel' => 'api', 'status' => 'complained',
        ]);
        SendLogEvent::record($log, 'complained', uniqid());
    }

    private function resumeDue(): int
    {
        return app(AutoResume::class)->run();
    }

    public function test_a_paid_mild_pause_lifts_after_24_hours_with_probation(): void
    {
        $user = $this->pause($this->user());
        $this->assertTrue($user->is_paused);
        Mail::assertQueued(AccountPaused::class);

        $this->travel(23)->hours();
        $this->assertSame(0, $this->resumeDue());
        $this->assertTrue($user->fresh()->is_paused);

        $this->travel(2)->hours();
        $this->assertSame(1, $this->resumeDue());

        $user = $user->fresh();
        $this->assertFalse($user->is_paused);
        $this->assertTrue($user->onProbation());
        $this->assertSame(1250, (int) $user->probation_daily_limit);
        $this->assertSame(1250, $user->effectiveDailyLimit());
        $this->assertEqualsWithDelta(7, now()->diffInDays($user->probation_until), 0.01);
        $this->assertSame(5000, (int) $user->daily_limit, 'the plan limit itself is never touched');
        $this->assertDatabaseHas('security_events', ['user_id' => $user->id, 'event' => AutoResume::EVENT]);
        $this->assertNotNull(AccountRestriction::where('user_id', $user->id)->where('type', 'pause')->value('lifted_at'));
        Mail::assertQueued(AccountResumed::class, fn ($m) => $m->templateVars()['probation_daily_limit'] === '1,250'
            && $m->templateVars()['chances_left'] === '2');
    }

    public function test_a_complaint_during_the_pause_pushes_the_resume_24_hours_out(): void
    {
        $user = $this->pause($this->user());

        $this->travel(20)->hours();
        $this->complaintNow($user);

        $this->travel(5)->hours(); // 25h after the pause, 5h after the complaint
        $this->assertSame(0, $this->resumeDue());

        $this->travel(20)->hours(); // 25h after the complaint
        $this->assertSame(1, $this->resumeDue());
        $this->assertFalse($user->fresh()->is_paused);
    }

    public function test_free_accounts_never_resume_by_themselves(): void
    {
        $user = $this->pause($this->user('free'));
        $this->travel(3)->days();

        $this->assertSame(0, $this->resumeDue());
        $this->assertTrue($user->fresh()->is_paused);
    }

    public function test_a_paid_marketing_plan_counts_as_paid(): void
    {
        $user = $this->user('free');
        $user->forceFill(['marketing_plan' => 'starter'])->save();
        $user = $this->pause($user->fresh());
        $this->travel(25)->hours();

        $this->assertSame(1, $this->resumeDue());
    }

    public function test_serious_pauses_never_resume_by_themselves(): void
    {
        $severe = $this->pause($this->user(), 'window_complaint_rate_severe');
        $flag = $this->pause($this->user(), 'complaint_after_flag');
        $manual = $this->pause($this->user(), 'window_complaint_rate', 'manual');
        $abuse = $this->pause($this->user(), 'brand_impersonation', 'abuse');
        $this->travel(3)->days();

        $this->assertSame(0, $this->resumeDue());
        foreach ([$severe, $flag, $manual, $abuse] as $u) {
            $this->assertTrue($u->fresh()->is_paused);
        }
    }

    public function test_probation_turns_the_review_limit_into_a_pause(): void
    {
        $user = $this->user();
        $user->forceFill(AutoResume::probationAttributes($user))->save();

        // 100 sent, 2 complaints = 2%: over the 0.08% review limit, far below
        // the 1,000-send floor of the pause rule.
        $now = now();
        $rows = [];
        foreach (['delivered' => 98, 'complained' => 2] as $status => $n) {
            for ($i = 0; $i < $n; $i++) {
                $rows[] = ['user_id' => $user->id, 'from_address' => 'hi@acme.test', 'to_address' => uniqid("r{$i}").'@x.test',
                    'subject' => 'Hi', 'channel' => 'api', 'status' => $status, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        SendLog::insert($rows);

        app(SuppressionService::class)->evaluateReputation($user->fresh());

        $user = $user->fresh();
        $this->assertTrue($user->is_paused);
        $this->assertSame('window_complaint_rate', $user->paused_details['rule']);
        $this->assertTrue($user->paused_details['probation']);
        $this->assertSame(1, $user->paused_details['strike']);
        $this->assertFalse(AccountRestriction::where('user_id', $user->id)->where('type', 'review')->exists());
    }

    public function test_without_probation_the_same_numbers_only_open_a_review(): void
    {
        $user = $this->user();
        $now = now();
        $rows = [];
        foreach (['delivered' => 98, 'complained' => 2] as $status => $n) {
            for ($i = 0; $i < $n; $i++) {
                $rows[] = ['user_id' => $user->id, 'from_address' => 'hi@acme.test', 'to_address' => uniqid("r{$i}").'@x.test',
                    'subject' => 'Hi', 'channel' => 'api', 'status' => $status, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        SendLog::insert($rows);

        app(SuppressionService::class)->evaluateReputation($user->fresh());

        $this->assertFalse($user->fresh()->is_paused);
        $this->assertTrue(AccountRestriction::where('user_id', $user->id)->where('type', 'review')->exists());
    }

    public function test_a_fourth_pause_for_phishing_stays_a_pause_for_an_operator(): void
    {
        $user = $this->user();
        $this->pastPause($user, 20);
        $this->pastPause($user, 12);
        $this->pastPause($user, 5);

        $user = $this->pause($user, 'complaint_after_flag');

        $this->assertTrue($user->is_paused);
        $this->assertFalse($user->isSuspended());
        $this->assertSame(4, $user->paused_details['strike']);
        $this->travel(3)->days();
        $this->assertSame(0, $this->resumeDue());
    }

    public function test_a_complaint_after_the_scan_but_before_the_lock_still_counts(): void
    {
        $user = $this->pause($this->user());
        $this->travel(25)->hours();

        // A complaint lands between the scan and the locked re-check.
        $resume = new class(app(SecurityLog::class), app(AppealService::class)) extends AutoResume
        {
            public ?\Closure $between = null;

            public function resumesAt(User $user): ?Carbon
            {
                $at = parent::resumesAt($user);
                if ($this->between) {
                    ($this->between)();
                    $this->between = null;
                }

                return $at;
            }
        };
        $resume->between = fn () => $this->complaintNow($user);

        $this->assertSame(0, $resume->run());
        $this->assertTrue($user->fresh()->is_paused);
    }

    public function test_the_fourth_pause_in_a_streak_suspends_with_the_reputation_category(): void
    {
        $user = $this->user();
        $this->pastPause($user, 20);
        $this->pastPause($user, 12);
        $this->pastPause($user, 5);

        $user = $this->pause($user);

        $this->assertFalse($user->is_paused);
        $this->assertTrue($user->isSuspended());
        $this->assertSame(SuspensionCategories::REPUTATION, $user->suspended_source);
        $this->assertSame(4, $user->suspended_details['strike']);
        $this->assertFalse(SuspensionCategories::isAbuse($user->suspended_source));
        $this->assertTrue(AccountRestriction::where('user_id', $user->id)->where('type', 'suspend')->where('source', 'reputation')->exists());
    }

    public function test_the_third_pause_still_resumes_and_is_the_final_warning(): void
    {
        $user = $this->user();
        $this->pastPause($user, 12);
        $this->pastPause($user, 5);

        $user = $this->pause($user);
        $this->assertSame(3, $user->paused_details['strike']);
        Mail::assertQueued(AccountPaused::class, fn ($m) => $m->templateVars()['final_warning'] === '1'
            && $m->templateVars()['strike_number'] === '3' && $m->templateVars()['auto_resume_at'] !== '');

        $this->travel(25)->hours();
        $this->assertSame(1, $this->resumeDue());
    }

    public function test_the_streak_resets_after_30_clean_days(): void
    {
        $user = $this->user();
        // A chain of three, the latest 31 days ago: the streak has ended.
        $this->pastPause($user, 60);
        $this->pastPause($user, 45);
        $this->pastPause($user, 31);

        $user = $this->pause($user);

        $this->assertTrue($user->is_paused);
        $this->assertSame(1, $user->paused_details['strike']);
    }

    public function test_a_chain_of_gaps_under_30_days_keeps_the_streak_alive(): void
    {
        $user = $this->user();
        // 70 days of history, but no gap of 30 days: still one streak.
        $this->pastPause($user, 70);
        $this->pastPause($user, 45);
        $this->pastPause($user, 20);

        $this->assertTrue($this->pause($user)->isSuspended());
    }

    public function test_self_resume_also_starts_probation(): void
    {
        $user = $this->pause($this->user('free'));
        $this->travel(1)->minutes();
        Sanctum::actingAs($user);

        $this->postJson('/api/health/self-resume', ['confirm' => true])->assertOk();

        $user = $user->fresh();
        $this->assertFalse($user->is_paused);
        $this->assertTrue($user->onProbation());
    }

    public function test_probation_never_loosens_a_stricter_one(): void
    {
        $user = $this->user();
        $user->forceFill(['probation_daily_limit' => 200, 'probation_until' => now()->addDays(14)])->save();

        $p = AutoResume::probationAttributes($user->fresh());

        $this->assertSame(200, $p['probation_daily_limit']);
        $this->assertEqualsWithDelta(14, now()->diffInDays($p['probation_until']), 0.01);
    }

    public function test_the_command_runs(): void
    {
        $user = $this->pause($this->user());
        $this->travel(25)->hours();

        $this->artisan('reputation:auto-resume')->expectsOutputToContain('1 account(s) resumed.')->assertSuccessful();
        $this->assertFalse($user->fresh()->is_paused);
    }
}
