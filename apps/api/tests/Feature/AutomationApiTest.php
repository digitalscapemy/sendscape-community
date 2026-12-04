<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Domain;
use App\Models\User;
use App\Services\AccountPurger;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AutomationApiTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(SesClient::class, new class extends SesClient
        {
            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                return 'fake';
            }
        });

        $this->user = User::factory()->create();
        Domain::create([
            'user_id' => $this->user->id, 'domain' => 'example.com', 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
        Sanctum::actingAs($this->user);
    }

    protected function graph(string $subject = 'Welcome'): array
    {
        return [
            'steps' => [
                ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 'user.created']],
                ['key' => 'welcome', 'type' => 'send_email', 'config' => ['from' => 'hi@example.com', 'subject' => $subject, 'html' => '<p>Hello</p>']],
            ],
            'connections' => [['from' => 'start', 'to' => 'welcome']],
        ];
    }

    public function test_crud_issues_and_enable_gate(): void
    {
        // A fresh automation is just a trigger with no event: saved, with an issue.
        $id = $this->postJson('/api/automations', ['name' => 'Welcome series'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'disabled')
            ->assertJsonPath('data.steps.0.type', 'trigger')
            ->assertJsonPath('data.issues.0.step', 'trigger')
            ->json('data.id');

        $this->postJson("/api/automations/{$id}/enable")->assertStatus(422)->assertJsonPath('issues.0.step', 'trigger');

        // An incomplete send step saves; it only blocks enabling.
        $incomplete = $this->graph('');
        $this->patchJson("/api/automations/{$id}", $incomplete)->assertOk()->assertJsonPath('data.issues.0.step', 'welcome');

        $this->patchJson("/api/automations/{$id}", $this->graph() + ['name' => 'Renamed'])
            ->assertOk()->assertJsonPath('data.issues', [])->assertJsonPath('data.name', 'Renamed');
        $this->postJson("/api/automations/{$id}/enable")->assertOk()->assertJsonPath('data.status', 'enabled');
        $this->getJson("/api/automations/{$id}")->assertOk()->assertJsonPath('data.trigger_event', 'user.created');
        $this->getJson('/api/automations')->assertOk()->assertJsonPath('data.0.steps_count', 2);

        $this->postJson("/api/automations/{$id}/stop")->assertOk()->assertJsonPath('data.status', 'disabled');
        $this->deleteJson("/api/automations/{$id}")->assertOk();
        $this->assertDatabaseCount('automations', 0);
    }

    public function test_structural_errors_refuse_to_save(): void
    {
        $bad = [
            'two triggers' => [[
                ['key' => 'a', 'type' => 'trigger', 'config' => []],
                ['key' => 'b', 'type' => 'trigger', 'config' => []],
            ], []],
            'dangling' => [[['key' => 'a', 'type' => 'trigger', 'config' => []]], [['from' => 'a', 'to' => 'nope']]],
            'unknown type' => [[['key' => 'a', 'type' => 'trigger'], ['key' => 'b', 'type' => 'sms']], [['from' => 'a', 'to' => 'b']]],
            'island cycle' => [[
                ['key' => 'a', 'type' => 'trigger'], ['key' => 'b', 'type' => 'delay'], ['key' => 'c', 'type' => 'delay'],
            ], [['from' => 'b', 'to' => 'c'], ['from' => 'c', 'to' => 'b']]],
            'bad branch' => [[['key' => 'a', 'type' => 'trigger'], ['key' => 'b', 'type' => 'delay']], [['from' => 'a', 'to' => 'b', 'type' => 'timeout']]],
            'cycle' => [[
                ['key' => 'a', 'type' => 'trigger'], ['key' => 'b', 'type' => 'delay'], ['key' => 'c', 'type' => 'delay'],
            ], [['from' => 'a', 'to' => 'b'], ['from' => 'b', 'to' => 'c'], ['from' => 'c', 'to' => 'b']]],
        ];

        foreach ($bad as $label => [$steps, $connections]) {
            $this->postJson('/api/automations', ['name' => $label, 'steps' => $steps, 'connections' => $connections])
                ->assertStatus(422);
        }
        $this->assertDatabaseCount('automations', 0);
    }

    public function test_config_rules(): void
    {
        $foreign = User::factory()->create()->contactGroups()->create(['name' => 'Theirs']);
        $graph = [
            'steps' => [
                ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 'sendscape:secret']],
                ['key' => 'mail', 'type' => 'send_email', 'config' => ['from' => 'hi@not-mine.com', 'subject' => 'x', 'html' => '<p>x</p>']],
                ['key' => 'wait', 'type' => 'delay', 'config' => ['duration' => '45 days']],
                ['key' => 'grp', 'type' => 'add_to_group', 'config' => ['group_id' => $foreign->id]],
                ['key' => 'upd', 'type' => 'contact_update', 'config' => ['unsubscribed' => false]],
            ],
            'connections' => [
                ['from' => 'start', 'to' => 'mail'], ['from' => 'mail', 'to' => 'wait'],
                ['from' => 'wait', 'to' => 'grp'], ['from' => 'grp', 'to' => 'upd'],
            ],
        ];

        $issues = $this->postJson('/api/automations', ['name' => 'x'] + $graph)->assertCreated()->json('data.issues');
        $this->assertEqualsCanonicalizing(['start', 'mail', 'wait', 'grp', 'upd'], array_column($issues, 'step'));
    }

    public function test_test_run_with_a_sandbox_address_and_run_detail(): void
    {
        $id = $this->postJson('/api/automations', ['name' => 'T'] + $this->graph())->assertCreated()->json('data.id');

        $run = $this->postJson("/api/automations/{$id}/test", ['email' => 'delivered@sandbox.sendscape.ai', 'payload' => ['plan' => 'pro']])
            ->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.steps.1.key', 'welcome')
            ->assertJsonPath('data.steps.1.status', 'completed')
            ->json('data');

        $this->getJson("/api/automations/{$id}/runs")->assertOk()->assertJsonPath('total', 1);
        $this->getJson("/api/automation-runs/{$run['id']}")->assertOk()->assertJsonPath('data.event.plan', 'pro');

        // A real address must already be a contact.
        $this->postJson("/api/automations/{$id}/test", ['email' => 'stranger@dest.com'])->assertStatus(422);
    }

    public function test_event_definitions_and_log(): void
    {
        $this->postJson('/api/events', ['name' => 'order.paid', 'schema' => ['amount' => 'number', 'paid' => 'boolean']])->assertCreated();
        $this->postJson('/api/events', ['name' => 'order.paid'])->assertStatus(422);
        $this->postJson('/api/events', ['name' => 'sendscape:contact.created'])->assertStatus(422);
        $this->postJson('/api/events', ['name' => 'x', 'schema' => ['a' => 'uuid']])->assertStatus(422);

        $this->postJson('/api/events/send', ['event' => 'order.paid', 'email' => 'p@dest.com', 'payload' => ['amount' => 'abc']])
            ->assertStatus(422)->assertJsonValidationErrors('payload.amount');
        $this->postJson('/api/events/send', ['event' => 'order.paid', 'email' => 'p@dest.com', 'payload' => ['amount' => '12.5', 'paid' => 'true']])
            ->assertStatus(202);

        $this->getJson('/api/events')->assertOk()->assertJsonPath('data.0.name', 'order.paid')->assertJsonPath('built_in.0', 'sendscape:contact.created');
        $this->getJson('/api/events/log')->assertOk()
            ->assertJsonPath('data.0.payload.amount', 12.5)
            ->assertJsonPath('data.0.payload.paid', true);
    }

    public function test_public_api_is_resend_shaped(): void
    {
        [$key, $plain] = ApiKey::mint($this->user, 'k');
        $this->app['auth']->forgetGuards();
        $auth = ['Authorization' => "Bearer {$plain}"];

        $id = $this->postJson('/v1/automations', ['name' => 'Welcome', 'status' => 'enabled'] + $this->graph(), $auth)
            ->assertCreated()->assertJsonPath('object', 'automation')->json('id');

        $this->postJson('/v1/events/send', ['event' => 'user.created', 'email' => 'steve@dest.com', 'payload' => ['plan' => 'pro']], $auth)
            ->assertStatus(202)->assertExactJson(['object' => 'event', 'event' => 'user.created']);

        $this->postJson('/v1/events/send', ['event' => 'user.created', 'email' => 'a@b.com', 'contact_id' => 1], $auth)->assertStatus(422);
        $this->postJson('/v1/events/send', ['event' => 'sendscape:email.opened', 'email' => 'a@b.com'], $auth)->assertStatus(422);

        $this->getJson('/v1/automations', $auth)->assertOk()->assertJsonPath('object', 'list')->assertJsonPath('data.0.id', $id);
        $this->getJson("/v1/automations/{$id}", $auth)->assertOk()->assertJsonPath('steps.1.key', 'welcome');
        $runs = $this->getJson("/v1/automations/{$id}/runs", $auth)->assertOk()->assertJsonPath('data.0.status', 'completed');
        $this->getJson("/v1/automations/{$id}/runs/".$runs->json('data.0.id'), $auth)->assertOk()->assertJsonPath('steps.0.key', 'start');

        $this->postJson("/v1/automations/{$id}/stop", [], $auth)->assertOk()->assertJsonPath('status', 'disabled');

        $foreign = User::factory()->create()->automations()->create(['name' => 'theirs']);
        $this->getJson("/v1/automations/{$foreign->id}", $auth)->assertNotFound();

        $this->deleteJson("/v1/automations/{$id}", [], $auth)->assertOk()->assertJsonPath('deleted', true);
    }

    public function test_purge_removes_automation_data(): void
    {
        $id = $this->postJson('/api/automations', ['name' => 'T'] + $this->graph())->json('data.id');
        $this->postJson("/api/automations/{$id}/test", ['email' => 'delivered@sandbox.sendscape.ai'])->assertCreated();
        $this->postJson('/api/events', ['name' => 'a.b'])->assertCreated();

        app(AccountPurger::class)->purge($this->user->fresh());

        foreach (['automations', 'automation_versions', 'automation_runs', 'automation_run_steps', 'contact_events', 'event_definitions'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }
}
