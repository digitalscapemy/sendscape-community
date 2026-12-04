<?php

namespace Tests\Feature;

use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Contact;
use App\Models\ContactEvent;
use App\Models\User;
use App\Services\AutomationEngine;
use App\Services\AutomationSwitch;
use App\Services\EventIngress;
use App\Support\AutomationGraph;
use App\Jobs\AdvanceAutomationRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Operating the engine: the platform pause, the stuck-run sweep and the
 * batched wake. No sends here - delay + contact_update flows are enough to
 * see whether a run moved.
 */
class AutomationOpsTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    /** trigger -> delay 1 hour -> set first_name "Woken". */
    protected function delayFlow(): Automation
    {
        $checked = AutomationGraph::check($this->user, [
            ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 'user.created']],
            ['key' => 'wait', 'type' => 'delay', 'config' => ['duration' => '1 hour']],
            ['key' => 'mark', 'type' => 'contact_update', 'config' => ['first_name' => 'Woken']],
        ], [
            ['from' => 'start', 'to' => 'wait'],
            ['from' => 'wait', 'to' => 'mark'],
        ]);
        $this->assertSame([], $checked['issues']);

        $a = $this->user->automations()->create(['name' => 'Flow', 'status' => 'enabled']);
        $a->saveGraph($checked['graph']);

        return $a;
    }

    protected function send(string $email): void
    {
        app(EventIngress::class)->send($this->user, ['event' => 'user.created', 'email' => $email]);
    }

    public function test_runs_go_to_the_automations_queue_not_default(): void
    {
        $this->delayFlow();
        Queue::fake();

        $this->send('amy@dest.com');

        Queue::assertPushedOn('automations', AdvanceAutomationRun::class);
        Queue::assertNotPushed(AdvanceAutomationRun::class, fn ($job) => $job->queue !== 'automations');
    }

    public function test_paused_engine_logs_events_but_enrols_nothing(): void
    {
        $this->delayFlow();
        app(AutomationSwitch::class)->set(true);

        $this->send('amy@dest.com');

        $this->assertSame(1, ContactEvent::count());
        $this->assertSame(0, AutomationRun::count());
        $this->assertFalse(app(AutomationEngine::class)->hasListeners($this->user, 'user.created'));
    }

    public function test_paused_engine_holds_parked_runs_and_resume_moves_them(): void
    {
        $this->delayFlow();
        $this->send('amy@dest.com');
        $run = AutomationRun::firstOrFail();
        $this->assertSame('waiting', $run->status);

        $this->artisan('automations:pause')->assertSuccessful();
        $this->travel(2)->hours();
        $this->artisan('automations:wake')->assertSuccessful();
        $this->assertSame('waiting', $run->fresh()->status, 'paused: the delay just runs long');

        $this->artisan('automations:pause', ['--resume' => true])->assertSuccessful();
        $this->artisan('automations:wake')->assertSuccessful();

        $this->assertSame('completed', $run->fresh()->status);
        $this->assertSame('Woken', Contact::where('email', 'amy@dest.com')->value('first_name'));
    }

    public function test_a_running_run_held_by_the_pause_is_redispatched_on_resume(): void
    {
        $this->delayFlow();
        $switch = app(AutomationSwitch::class);

        // Enrol while running, then pause BEFORE the job advances: simulate
        // by enrolling, rewinding the run to the trigger and pausing.
        $this->send('amy@dest.com');
        $run = AutomationRun::firstOrFail();
        $run->forceFill(['status' => 'running', 'current_step_key' => 'wait', 'wake_at' => null])->save();
        $switch->set(true);
        app(AutomationEngine::class)->advance($run->id);
        $this->assertSame('running', $run->fresh()->status, 'advance is a no-op while paused');

        // Resume through the superadmin endpoint: redispatch happens at once,
        // not after the 15-minute stuck sweep.
        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->patchJson('/api/superadmin/integrations/automations', ['paused' => false])
            ->assertOk()
            ->assertJsonPath('data.automations.paused', false);

        $this->assertFalse($switch->paused());
        $run->refresh();
        $this->assertSame('waiting', $run->status, 'the delay step ran again and parked');
        $this->assertSame('wait', $run->current_step_key);
    }

    public function test_stuck_running_runs_are_redispatched_after_the_threshold_only(): void
    {
        $this->delayFlow();
        $this->send('amy@dest.com');
        $run = AutomationRun::firstOrFail();

        // A run that lost its job: running, pointed at the next step, quiet.
        $run->forceFill(['status' => 'running', 'current_step_key' => 'mark', 'wake_at' => null])->save();

        $engine = app(AutomationEngine::class);
        $this->assertSame(0, $engine->reap(), 'fresh rows are left alone');

        $this->travel(AutomationEngine::STUCK_AFTER_MINUTES + 1)->minutes();
        $this->assertSame(1, $engine->reap());
        $this->assertSame('completed', $run->fresh()->status);
        $this->assertSame(0, $engine->reap(), 'nothing left to reap');
    }

    public function test_wake_takes_batches_until_every_due_run_moved(): void
    {
        $this->delayFlow();
        foreach (range(1, 7) as $i) {
            $this->send("c{$i}@dest.com");
        }
        $this->assertSame(7, AutomationRun::where('status', 'waiting')->count());

        $this->travel(2)->hours();
        // Batches of 3: one tick still moves all seven.
        $this->assertSame(7, app(AutomationEngine::class)->wake(3));
        $this->assertSame(7, AutomationRun::where('status', 'completed')->count());
    }

    public function test_superadmin_integrations_lists_the_switch_and_non_superadmins_cannot_flip_it(): void
    {
        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->getJson('/api/superadmin/integrations')->assertOk()->assertJsonPath('data.automations.paused', false);
        $this->patchJson('/api/superadmin/integrations/automations', ['paused' => true])->assertOk()->assertJsonPath('data.automations.paused', true);
        $this->patchJson('/api/superadmin/integrations/automations', [])->assertUnprocessable();

        Sanctum::actingAs($this->user);
        $this->patchJson('/api/superadmin/integrations/automations', ['paused' => false])->assertForbidden();
        $this->assertTrue(app(AutomationSwitch::class)->paused());
    }
}
