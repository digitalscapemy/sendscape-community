<?php

namespace Tests\Feature;

use App\Models\AccountRestriction;
use App\Models\SendLog;
use App\Models\User;
use App\Services\SuppressionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A mild automatic pause can be lifted by the customer, once per 30 days. */
class SelfResumeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function logs(User $user, string $status, int $n): void
    {
        $now = now();
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $rows[] = [
                'user_id' => $user->id, 'from_address' => 'hi@acme.test', 'to_address' => uniqid("r{$i}").'@x.test',
                'subject' => 'Hi', 'channel' => 'api', 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            SendLog::insert($chunk);
        }
    }

    /** 2,000 sent, 3 complaints: the ordinary AWS-limit pause. */
    private function mildlyPaused(): User
    {
        $user = User::factory()->create();
        $this->logs($user, 'delivered', 1997);
        $this->logs($user, 'complained', 3);
        app(SuppressionService::class)->evaluateReputation($user->fresh());
        $this->assertTrue($user->fresh()->is_paused);
        $this->travel(1)->minutes();

        return $user->fresh();
    }

    public function test_a_mildly_paused_customer_resumes_once_and_old_evidence_stops_counting(): void
    {
        $user = $this->mildlyPaused();
        Sanctum::actingAs($user);

        $this->getJson('/api/health')->assertOk()->assertJsonPath('data.self_resume.eligible', true);
        $this->postJson('/api/health/self-resume')->assertUnprocessable(); // must confirm
        $this->postJson('/api/health/self-resume', ['confirm' => true])->assertOk();

        $this->assertFalse($user->fresh()->is_paused);
        $this->assertNotNull(AccountRestriction::where('user_id', $user->id)->where('type', 'pause')->value('lifted_at'));
        $this->assertDatabaseHas('security_events', ['user_id' => $user->id, 'event' => 'account.self_resumed']);

        // The same complaints do not pause it again.
        $this->travel(1)->minutes();
        app(SuppressionService::class)->evaluateReputation($user->fresh());
        $this->assertFalse($user->fresh()->is_paused);
    }

    public function test_a_second_pause_within_30_days_needs_an_appeal(): void
    {
        $user = $this->mildlyPaused();
        Sanctum::actingAs($user);
        $this->postJson('/api/health/self-resume', ['confirm' => true])->assertOk();

        $this->travel(2)->days();
        $this->logs($user, 'delivered', 1997);
        $this->logs($user, 'complained', 3);
        app(SuppressionService::class)->evaluateReputation($user->fresh());
        $this->assertTrue($user->fresh()->is_paused);

        Sanctum::actingAs($user->fresh());
        $this->getJson('/api/health')->assertJsonPath('data.self_resume.eligible', false)
            ->assertJsonPath('data.self_resume.reason', 'used_recently');
        $this->postJson('/api/health/self-resume', ['confirm' => true])->assertUnprocessable()
            ->assertJsonPath('reason', 'used_recently');
        $this->assertTrue($user->fresh()->is_paused);
    }

    public function test_severe_manual_and_flag_pauses_cannot_be_self_resumed(): void
    {
        $severe = User::factory()->create();
        $this->logs($severe, 'delivered', 290);
        $this->logs($severe, 'complained', 5);
        app(SuppressionService::class)->evaluateReputation($severe->fresh());

        $manual = User::factory()->create();
        $manual->forceFill(User::pauseAttributes('Spam campaign', 'manual'))->save();

        foreach ([$severe, $manual] as $user) {
            $this->assertTrue($user->fresh()->is_paused);
            Sanctum::actingAs($user->fresh());
            $this->getJson('/api/health')->assertJsonPath('data.self_resume.reason', 'needs_review');
            $this->postJson('/api/health/self-resume', ['confirm' => true])->assertUnprocessable();
            $this->assertTrue($user->fresh()->is_paused);
        }
    }

    public function test_the_24_hour_bounce_pause_can_be_self_resumed_but_the_severe_one_cannot(): void
    {
        // 6% hard bounces with 12 of them: the ordinary 24-hour bounce pause.
        $user = User::factory()->create();
        $this->logs($user, 'delivered', 188);
        $this->logs($user, 'bounced', 12);
        app(SuppressionService::class)->evaluateReputation($user->fresh());
        $user->refresh();
        $this->assertTrue($user->is_paused);
        $this->assertSame('window_bounce_rate_pause', $user->paused_details['rule']);

        Sanctum::actingAs($user);
        $this->getJson('/api/health')->assertOk()->assertJsonPath('data.self_resume.eligible', true);

        // 15% with 30 of them: severe - an appeal, not a button.
        $severe = User::factory()->create();
        $this->logs($severe, 'delivered', 170);
        $this->logs($severe, 'bounced', 30);
        app(SuppressionService::class)->evaluateReputation($severe->fresh());
        $severe->refresh();
        $this->assertSame('window_bounce_rate_severe', $severe->paused_details['rule']);

        Sanctum::actingAs($severe);
        $this->getJson('/api/health')->assertOk()
            ->assertJsonPath('data.self_resume.eligible', false)
            ->assertJsonPath('data.self_resume.reason', 'needs_review');
    }

    public function test_an_unpaused_account_has_nothing_to_resume(): void
    {
        Sanctum::actingAs($user = User::factory()->create());

        $this->getJson('/api/health')->assertJsonPath('data.self_resume.reason', 'not_paused');
        $this->postJson('/api/health/self-resume', ['confirm' => true])->assertUnprocessable();
    }
}
