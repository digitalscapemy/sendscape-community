<?php

namespace Tests\Feature;

use App\Mail\AccountPaused;
use App\Mail\ReputationWarning;
use App\Models\AccountRestriction;
use App\Models\BroadcastRecipient;
use App\Models\Domain;
use App\Models\SendLog;
use App\Models\User;
use App\Services\AccountHealth;
use App\Services\AutoResume;
use App\Services\SuppressionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Auto-resume phase 2: 24h warnings with headroom, the dashboard notice, the final-warning culprits. */
class ReputationWarningPhase2Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function logs(User $user, string $status, int $n, $at = null, ?int $domainId = null): array
    {
        $at ??= now();
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $ids[] = SendLog::insertGetId([
                'user_id' => $user->id, 'domain_id' => $domainId, 'from_address' => 'hi@acme.test',
                'to_address' => uniqid("r{$i}").'@x.test', 'subject' => 'Hi', 'channel' => 'api',
                'status' => $status, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }

        return $ids;
    }

    private function paid(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['plan' => 'starter', 'daily_limit' => 5000])->save();

        return $user->fresh();
    }

    public function test_a_bad_last_24_hours_warns_even_when_the_history_is_clean(): void
    {
        $user = User::factory()->create();
        // Clean history: 1,000 delivered two days ago.
        $this->logs($user, 'delivered', 1000, now()->subDays(2));
        // Last 24h: 2 hard bounces in 40 = 5%, over the 2% warning line, under
        // the review floor of 3 bounces. Lifetime is 0.19%: no warning there.
        $this->logs($user, 'delivered', 38);
        $this->logs($user, 'bounced', 2);

        app(SuppressionService::class)->evaluateReputation($user->fresh());

        $this->assertFalse($user->fresh()->is_paused);
        Mail::assertQueued(ReputationWarning::class, function (ReputationWarning $m) {
            $v = $m->templateVars();

            return $v['metric'] === 'bounce' && $v['window'] === 'the last 24 hours'
                && $v['remaining'] === '1' && $v['noun'] === 'hard bounce' && $v['probation'] === '';
        });
    }

    public function test_on_probation_the_warning_says_it_would_pause(): void
    {
        $user = User::factory()->create();
        $user->forceFill(AutoResume::probationAttributes($user))->save();
        // 1 complaint in 900 = 0.11%: over half the 0.08% limit, one short of
        // the two complaints that trip it.
        $this->logs($user, 'delivered', 899);
        $this->logs($user, 'complained', 1);

        app(SuppressionService::class)->evaluateReputation($user->fresh());

        $this->assertFalse($user->fresh()->is_paused);
        Mail::assertQueued(ReputationWarning::class, fn (ReputationWarning $m) => $m->templateVars()['probation'] === '1'
            && $m->templateVars()['remaining'] === '1' && $m->templateVars()['noun'] === 'spam complaint');
    }

    public function test_health_headroom_says_pause_while_on_probation(): void
    {
        $user = User::factory()->create();
        $user->forceFill(AutoResume::probationAttributes($user))->save();
        $this->logs($user, 'delivered', 100);

        $metrics = collect(app(AccountHealth::class)->report($user->fresh(), false)['metrics'])->keyBy('key');

        $this->assertStringContainsString('would pause sending (you are on probation)', $metrics['complaint_rate_window']['headroom']);
    }

    public function test_the_dashboard_notice_shows_when_a_pause_lifts(): void
    {
        $user = $this->paid();
        app(SuppressionService::class)->pause($user, 'Complaint rate too high.', 'reputation', ['rule' => 'window_complaint_rate']);
        Sanctum::actingAs($user->fresh());

        $notice = $this->getJson('/api/auth/me')->assertOk()->json('account.sending_notice');

        $this->assertSame('paused', $notice['type']);
        $this->assertNotNull($notice['resumes_at']);
        $this->assertTrue($notice['self_resume']);
    }

    public function test_a_pause_that_needs_an_appeal_has_no_resume_time(): void
    {
        $user = $this->paid();
        app(SuppressionService::class)->pause($user, 'Phishing.', 'reputation', ['rule' => 'complaint_after_flag']);
        Sanctum::actingAs($user->fresh());

        $notice = $this->getJson('/api/auth/me')->assertOk()->json('account.sending_notice');

        $this->assertSame('paused', $notice['type']);
        $this->assertNull($notice['resumes_at']);
        $this->assertFalse($notice['self_resume']);
    }

    public function test_the_dashboard_notice_shows_probation_and_nothing_when_healthy(): void
    {
        $user = $this->paid();
        Sanctum::actingAs($user);
        $this->assertNull($this->getJson('/api/auth/me')->json('account.sending_notice'));

        $user->forceFill(AutoResume::probationAttributes($user))->save();
        $notice = $this->getJson('/api/auth/me')->assertOk()->json('account.sending_notice');

        $this->assertSame('probation', $notice['type']);
        $this->assertSame(1250, $notice['daily_limit']);
    }

    public function test_the_final_warning_names_the_domain_and_broadcast(): void
    {
        $user = $this->paid();
        foreach ([12, 5] as $daysAgo) {
            $r = new AccountRestriction;
            $r->forceFill([
                'user_id' => $user->id, 'type' => 'pause', 'source' => 'reputation', 'reason' => 'old',
                'details' => ['rule' => 'window_complaint_rate'],
                'started_at' => now()->subDays($daysAgo), 'lifted_at' => now()->subDays($daysAgo)->addDay(),
            ])->save();
        }
        $news = Domain::create(['user_id' => $user->id, 'domain' => 'news.acme.test', 'verification_status' => 'verified', 'sending_enabled' => true]);
        $main = Domain::create(['user_id' => $user->id, 'domain' => 'acme.test', 'verification_status' => 'verified', 'sending_enabled' => true]);
        $broadcast = $user->broadcasts()->create(['subject' => 'November <offer>', 'status' => 'sent']);

        foreach ($this->logs($user, 'complained', 4, now()->subHours(3), $news->id) as $id) {
            BroadcastRecipient::create(['broadcast_id' => $broadcast->id, 'email' => uniqid().'@x.test', 'status' => 'sent', 'send_log_id' => $id]);
        }
        $this->logs($user, 'complained', 1, now()->subHours(3), $main->id);

        app(SuppressionService::class)->pause($user, 'Complaint rate too high.', 'reputation', ['rule' => 'window_complaint_rate']);

        Mail::assertQueued(AccountPaused::class, function (AccountPaused $m) {
            $v = $m->templateVars();

            return $v['final_warning'] === '1' && $v['top_domain'] === 'news.acme.test' && $v['top_broadcast'] === 'November <offer>';
        });
        // The subject is escaped when it lands in the HTML.
        Mail::assertQueued(AccountPaused::class, fn (AccountPaused $m) => str_contains($m->renderTemplate()['html'], 'November &lt;offer&gt;'));
    }
}
