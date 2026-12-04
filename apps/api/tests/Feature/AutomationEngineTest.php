<?php

namespace Tests\Feature;

use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\QuotaCounter;
use App\Models\SendLog;
use App\Models\Suppression;
use App\Models\User;
use App\Services\AutomationEngine;
use App\Services\DnsLookup;
use App\Services\EventIngress;
use App\Services\SesClient;
use App\Support\AutomationGraph;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AutomationEngineTest extends TestCase
{
    use RefreshDatabase;

    protected SesClient $ses;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ses = new class extends SesClient
        {
            public array $sent = [];

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->sent[] = compact('from', 'to', 'subject', 'html', 'headers');

                return 'fake-'.count($this->sent);
            }
        };
        $this->app->instance(SesClient::class, $this->ses);
        $this->app->instance(DnsLookup::class, new class extends DnsLookup
        {
            public function addresses(string $host): array
            {
                return ['93.184.216.34'];
            }
        });

        $this->user = User::factory()->create();
        Domain::create([
            'user_id' => $this->user->id, 'domain' => 'example.com', 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
    }

    protected function automation(array $steps, array $connections, string $status = 'enabled'): Automation
    {
        $checked = AutomationGraph::check($this->user, $steps, $connections);
        $this->assertSame([], $checked['issues'], json_encode($checked['issues']));

        $a = $this->user->automations()->create(['name' => 'Flow', 'status' => $status]);
        $a->saveGraph($checked['graph']);

        return $a;
    }

    protected function email(string $key, string $subject = 'Hi {{contact.first_name|there}}, your {{event.plan}} plan'): array
    {
        return ['key' => $key, 'type' => 'send_email', 'config' => [
            'from' => 'hello@example.com', 'subject' => $subject, 'html' => '<p>Order {{event.order_id}}</p>', 'editor_mode' => 'html',
        ]];
    }

    protected function send(string $event, string $email, array $payload = []): void
    {
        app(EventIngress::class)->send($this->user, ['event' => $event, 'email' => $email, 'payload' => $payload]);
    }

    public function test_trigger_send_delay_condition_branches(): void
    {
        $this->automation([
            ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 'user.created']],
            $this->email('welcome'),
            ['key' => 'wait', 'type' => 'delay', 'config' => ['duration' => '1 hour']],
            ['key' => 'is_pro', 'type' => 'condition', 'config' => ['type' => 'rule', 'field' => 'event.plan', 'operator' => 'eq', 'value' => 'pro']],
            $this->email('pro_tips', 'Pro tips'),
            $this->email('upsell', 'Go pro'),
        ], [
            ['from' => 'start', 'to' => 'welcome'],
            ['from' => 'welcome', 'to' => 'wait'],
            ['from' => 'wait', 'to' => 'is_pro'],
            ['from' => 'is_pro', 'to' => 'pro_tips', 'type' => 'condition_met'],
            ['from' => 'is_pro', 'to' => 'upsell', 'type' => 'condition_not_met'],
        ]);

        $this->send('user.created', 'amy@dest.com', ['plan' => 'pro', 'order_id' => 'A-1']);

        // Contact auto-created, welcome sent, then parked on the delay.
        $contact = Contact::where('email', 'amy@dest.com')->firstOrFail();
        $run = AutomationRun::firstOrFail();
        $this->assertSame('waiting', $run->status);
        $this->assertSame('wait', $run->current_step_key);
        $this->assertCount(1, $this->ses->sent);
        $this->assertSame('Hi there, your pro plan', $this->ses->sent[0]['subject']);
        $this->assertStringContainsString('Order A-1', $this->ses->sent[0]['html']);
        $this->assertStringContainsString('/one-click>', $this->ses->sent[0]['headers']['List-Unsubscribe']);
        $this->assertSame('automation', SendLog::firstOrFail()->channel);

        // Not due yet.
        $this->artisan('automations:wake')->assertSuccessful();
        $this->assertSame('waiting', $run->fresh()->status);

        $this->travel(61)->minutes();
        $this->artisan('automations:wake')->assertSuccessful();

        $run->refresh();
        $this->assertSame('completed', $run->status);
        $this->assertCount(2, $this->ses->sent);
        $this->assertSame('Pro tips', $this->ses->sent[1]['subject']);
        $this->assertSame(
            ['start', 'welcome', 'wait', 'is_pro', 'pro_tips'],
            $run->steps()->pluck('step_key')->all(),
        );
        $this->assertSame(1, $contact->user->automations()->first()->runs_total);
    }

    public function test_wait_for_event_received_with_filter_and_timeout(): void
    {
        $this->automation([
            ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 'order.placed']],
            ['key' => 'paid', 'type' => 'wait_for_event', 'config' => [
                'event_name' => 'order.paid', 'timeout' => '2 days',
                'filter_rule' => ['type' => 'rule', 'field' => 'event.order_id', 'operator' => 'eq', 'value' => ['var' => 'event.order_id']],
            ]],
            $this->email('receipt', 'Receipt for {{wait_events.order.paid.order_id}}'),
            $this->email('reminder', 'Still want it?'),
        ], [
            ['from' => 'start', 'to' => 'paid'],
            ['from' => 'paid', 'to' => 'receipt', 'type' => 'event_received'],
            ['from' => 'paid', 'to' => 'reminder', 'type' => 'timeout'],
        ]);

        $this->send('order.placed', 'a@dest.com', ['order_id' => 'A1']);
        $this->send('order.placed', 'b@dest.com', ['order_id' => 'B1']);
        $this->assertSame(2, AutomationRun::where('status', 'waiting')->count());

        // Another order's payment does not resume A's run.
        $this->send('order.paid', 'a@dest.com', ['order_id' => 'OTHER']);
        $this->assertSame(2, AutomationRun::where('status', 'waiting')->count());

        $this->send('order.paid', 'a@dest.com', ['order_id' => 'A1']);
        $this->assertSame('Receipt for A1', $this->ses->sent[0]['subject']);

        // B never pays: timeout branch.
        $this->travel(3)->days();
        $this->artisan('automations:wake');
        $this->assertSame('Still want it?', $this->ses->sent[1]['subject']);
        $this->assertSame(0, AutomationRun::whereIn('status', AutomationRun::ACTIVE)->count());
    }

    public function test_unsubscribed_and_suppressed_contacts_skip_sends_but_the_flow_runs(): void
    {
        $group = $this->user->contactGroups()->create(['name' => 'Seen']);
        $this->automation([
            ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 'ping']],
            $this->email('mail'),
            ['key' => 'tag', 'type' => 'add_to_group', 'config' => ['group_id' => $group->id]],
        ], [
            ['from' => 'start', 'to' => 'mail'],
            ['from' => 'mail', 'to' => 'tag'],
        ]);

        $this->user->contacts()->create(['email' => 'gone@dest.com', 'unsubscribed_at' => now()]);
        $this->user->contacts()->create(['email' => 'bounced@dest.com']);
        Suppression::create(['user_id' => $this->user->id, 'address' => 'bounced@dest.com', 'reason' => 'bounce']);

        $this->send('ping', 'gone@dest.com');
        $this->send('ping', 'bounced@dest.com');

        $this->assertCount(0, $this->ses->sent);
        foreach (AutomationRun::with('steps')->get() as $run) {
            $this->assertSame('completed', $run->status);
            $this->assertSame('skipped', $run->steps->firstWhere('step_key', 'mail')->status);
            $this->assertSame('completed', $run->steps->firstWhere('step_key', 'tag')->status);
        }
        $this->assertSame(2, $group->contacts()->count());
    }

    public function test_contact_update_webhook_and_delete(): void
    {
        Http::fake(['hooks.example.org/*' => Http::response(['ok' => true])]);

        $this->automation([
            ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 'signup']],
            ['key' => 'upd', 'type' => 'contact_update', 'config' => [
                'first_name' => ['var' => 'event.name'],
                'properties' => ['plan' => ['var' => 'event.plan'], 'source' => 'automation'],
            ]],
            ['key' => 'hook', 'type' => 'webhook', 'config' => ['url' => 'https://hooks.example.org/in', 'secret' => 'shh']],
        ], [
            ['from' => 'start', 'to' => 'upd'],
            ['from' => 'upd', 'to' => 'hook'],
        ]);

        $this->send('signup', 'zed@dest.com', ['name' => 'Zed', 'plan' => 'pro']);

        $contact = Contact::where('email', 'zed@dest.com')->firstOrFail();
        $this->assertSame('Zed', $contact->first_name);
        $this->assertSame(['plan' => 'pro', 'source' => 'automation'], $contact->properties);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://hooks.example.org/in'
                && $request->hasHeader('Sendscape-Signature')
                && $request['type'] === 'automation.webhook'
                && $request['event']['plan'] === 'pro';
        });
        $this->assertSame('completed', AutomationRun::firstOrFail()->status);
    }

    public function test_a_failing_webhook_fails_the_run(): void
    {
        Http::fake(['*' => Http::response('nope', 500)]);
        $this->automation([
            ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 'x']],
            ['key' => 'hook', 'type' => 'webhook', 'config' => ['url' => 'https://hooks.example.org/in']],
            $this->email('after'),
        ], [['from' => 'start', 'to' => 'hook'], ['from' => 'hook', 'to' => 'after']]);

        $this->send('x', 'q@dest.com');

        $run = AutomationRun::firstOrFail();
        $this->assertSame('failed', $run->status);
        $this->assertSame('HTTP 500', $run->error);
        $this->assertCount(0, $this->ses->sent);
    }

    public function test_disabled_automations_do_not_enrol_and_edits_do_not_move_running_runs(): void
    {
        $a = $this->automation([
            ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 'go']],
            ['key' => 'pause', 'type' => 'delay', 'config' => ['duration' => '1 day']],
            $this->email('v1', 'Version one'),
        ], [['from' => 'start', 'to' => 'pause'], ['from' => 'pause', 'to' => 'v1']]);

        $this->send('go', 'r@dest.com');

        // Edit while the run is parked: the run keeps executing version 1.
        $checked = AutomationGraph::check($this->user, [
            ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 'go']],
            $this->email('v2', 'Version two'),
        ], [['from' => 'start', 'to' => 'v2']]);
        $a->saveGraph($checked['graph']);
        $a->update(['status' => 'disabled']);

        $this->send('go', 'other@dest.com');
        $this->assertSame(1, AutomationRun::count());

        $this->travel(2)->days();
        $this->artisan('automations:wake');
        $this->assertSame(['Version one'], array_column($this->ses->sent, 'subject'));
    }

    public function test_sandbox_contacts_go_through_the_sandbox_path(): void
    {
        $this->automation([
            ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 's']],
            $this->email('mail'),
        ], [['from' => 'start', 'to' => 'mail']]);

        $this->send('s', 'delivered@sandbox.sendscape.ai');

        $this->assertCount(0, $this->ses->sent);
        $this->assertSame('sandbox', SendLog::firstOrFail()->channel);
        $this->assertSame('completed', AutomationRun::firstOrFail()->status);
    }

    public function test_built_in_contact_created_trigger(): void
    {
        $this->automation([
            ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 'sendscape:contact.created']],
            $this->email('mail', 'Welcome'),
        ], [['from' => 'start', 'to' => 'mail']]);

        Sanctum::actingAs($this->user);
        $this->postJson('/api/contacts', ['email' => 'new@dest.com'])->assertCreated();
        $this->postJson('/api/contacts/import', ['contacts' => [['email' => 'imp1@dest.com'], ['email' => 'imp2@dest.com']]])->assertOk();

        $this->assertSame(['Welcome', 'Welcome', 'Welcome'], array_column($this->ses->sent, 'subject'));
    }

    public function test_cancelling_a_waiting_run(): void
    {
        $this->automation([
            ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 'c']],
            ['key' => 'pause', 'type' => 'delay', 'config' => ['duration' => '1 hour']],
            $this->email('mail'),
        ], [['from' => 'start', 'to' => 'pause'], ['from' => 'pause', 'to' => 'mail']]);

        $this->send('c', 'k@dest.com');
        $run = AutomationRun::firstOrFail();

        Sanctum::actingAs($this->user);
        $this->postJson("/api/automation-runs/{$run->id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson("/api/automation-runs/{$run->id}/cancel")->assertStatus(409);

        $this->travel(2)->hours();
        $this->artisan('automations:wake');
        $this->assertCount(0, $this->ses->sent);
    }

    public function test_a_cancel_that_lands_mid_tick_stops_the_run_for_good(): void
    {
        // The customer cancels while the job is inside a slow step (here the
        // webhook). The job must not send the next email, and must not park
        // the run on the delay - which would bring it back to life.
        Http::fake(['hooks.example.org/*' => function () {
            app(AutomationEngine::class)->cancel(AutomationRun::firstOrFail());

            return Http::response(['ok' => true]);
        }]);

        $this->automation([
            ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 'mid']],
            ['key' => 'hook', 'type' => 'webhook', 'config' => ['url' => 'https://hooks.example.org/in']],
            $this->email('first'),
            ['key' => 'pause', 'type' => 'delay', 'config' => ['duration' => '1 hour']],
            $this->email('second'),
        ], [
            ['from' => 'start', 'to' => 'hook'],
            ['from' => 'hook', 'to' => 'first'],
            ['from' => 'first', 'to' => 'pause'],
            ['from' => 'pause', 'to' => 'second'],
        ]);

        $this->send('mid', 'm@dest.com');

        $run = AutomationRun::firstOrFail();
        $this->assertSame('cancelled', $run->status);
        $this->assertNull($run->wake_at);
        $this->assertCount(0, $this->ses->sent);

        $this->travel(2)->hours();
        $this->artisan('automations:wake');
        $this->assertCount(0, $this->ses->sent);
        $this->assertSame('cancelled', $run->fresh()->status);
    }

    public function test_a_cancel_during_the_last_step_is_not_overwritten_as_completed(): void
    {
        Http::fake(['hooks.example.org/*' => function () {
            app(AutomationEngine::class)->cancel(AutomationRun::firstOrFail());

            return Http::response(['ok' => true]);
        }]);

        $this->automation([
            ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 'end']],
            ['key' => 'hook', 'type' => 'webhook', 'config' => ['url' => 'https://hooks.example.org/in']],
        ], [['from' => 'start', 'to' => 'hook']]);

        $this->send('end', 'e@dest.com');

        $this->assertSame('cancelled', AutomationRun::firstOrFail()->status);
    }
}
