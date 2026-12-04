<?php

namespace Tests\Feature;

use App\Models\Automation;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use App\Services\AnthropicConfig;
use App\Services\AutomationAiDrafter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The drag-and-drop editor: stored canvas positions (not versioned),
 * unconnected draft steps, and "Build with AI".
 */
class AutomationCanvasTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        Domain::create([
            'user_id' => $this->user->id, 'domain' => 'example.com', 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
        Sanctum::actingAs($this->user);
    }

    protected function graph(): array
    {
        return [
            'steps' => [
                ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 'user.created']],
                ['key' => 'wait', 'type' => 'delay', 'config' => ['duration' => '1 day']],
            ],
            'connections' => [['from' => 'start', 'to' => 'wait']],
        ];
    }

    public function test_layout_saves_without_a_new_version_and_drops_junk(): void
    {
        $id = $this->postJson('/api/automations', ['name' => 'A'] + $this->graph())->assertCreated()->json('data.id');
        $versions = Automation::find($id)->versions()->count();

        $this->patchJson("/api/automations/$id", ['layout' => [
            'start' => ['x' => 10, 'y' => 20.55],
            'wait' => ['x' => 999999, 'y' => -5],
            'ghost' => ['x' => 1, 'y' => 1],
            'bad' => 'nope',
        ]])->assertOk()
            ->assertJsonPath('data.layout.start.x', 10)
            ->assertJsonPath('data.layout.start.y', 20.6)
            ->assertJsonPath('data.layout.wait.x', 100000)
            ->assertJsonMissingPath('data.layout.ghost')
            ->assertJsonMissingPath('data.layout.bad');

        $this->assertSame($versions, Automation::find($id)->versions()->count());
        $this->getJson("/api/automations/$id")->assertJsonPath('data.layout.start.x', 10);

        // Removing a step drops its position on the next read.
        $this->patchJson("/api/automations/$id", [
            'steps' => [['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 'user.created']]],
            'connections' => [],
        ])->assertOk()->assertJsonMissingPath('data.layout.wait');
    }

    public function test_layout_is_account_scoped(): void
    {
        $id = $this->postJson('/api/automations', ['name' => 'A'] + $this->graph())->json('data.id');
        Sanctum::actingAs(User::factory()->create());
        $this->patchJson("/api/automations/$id", ['layout' => ['start' => ['x' => 1, 'y' => 1]]])->assertNotFound();
    }

    public function test_unconnected_step_saves_as_an_issue_and_blocks_enabling(): void
    {
        $g = $this->graph();
        $g['steps'][] = ['key' => 'loose', 'type' => 'delay', 'config' => ['duration' => '2 days']];

        $id = $this->postJson('/api/automations', ['name' => 'A'] + $g)
            ->assertCreated()
            ->assertJsonFragment(['step' => 'loose', 'message' => 'Connect this step to the flow, or delete it.'])
            ->json('data.id');

        $this->postJson("/api/automations/$id/enable")->assertStatus(422)->assertJsonPath('issues.0.step', 'loose');
    }

    protected function fakeAi(string ...$answers): void
    {
        Setting::set('anthropic.api_key', 'sk-test');
        Setting::set('anthropic.enabled', '1');
        $this->app->instance(AutomationAiDrafter::class, new class(app(AnthropicConfig::class), $answers) extends AutomationAiDrafter
        {
            public array $calls = [];

            public function __construct(AnthropicConfig $c, protected array $answers)
            {
                parent::__construct($c);
            }

            protected function send(string $system, array $messages): string
            {
                $this->calls[] = $messages;

                return array_shift($this->answers);
            }
        });
    }

    protected function answer(array $steps, array $connections, string $name = 'Welcome'): string
    {
        return json_encode([
            'name' => $name,
            'steps' => array_map(fn ($s) => ['key' => $s[0], 'type' => $s[1], 'config_json' => json_encode($s[2])], $steps),
            'connections' => array_map(fn ($c) => ['from' => $c[0], 'to' => $c[1], 'type' => $c[2] ?? 'default'], $connections),
        ]);
    }

    public function test_ai_draft_returns_a_checked_graph_and_saves_nothing(): void
    {
        $this->fakeAi($this->answer([
            ['trigger', 'trigger', ['event_name' => 'user.created']],
            ['welcome', 'send_email', ['from' => 'hi@example.com', 'subject' => 'Hi {{contact.first_name|there}}', 'html' => '<p>Welcome!</p>']],
        ], [['trigger', 'welcome']]));

        $this->postJson('/api/automations/ai-draft', ['prompt' => 'Send a welcome email when someone signs up'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Welcome')
            ->assertJsonPath('data.steps.1.config.subject', 'Hi {{contact.first_name|there}}')
            ->assertJsonPath('data.connections.0.to', 'welcome')
            ->assertJsonPath('data.issues', []);

        $this->assertDatabaseCount('automations', 0);
    }

    public function test_ai_draft_repairs_once_then_gives_up(): void
    {
        $cycle = $this->answer([
            ['trigger', 'trigger', ['event_name' => 'a']], ['x', 'delay', ['duration' => '1 day']], ['y', 'delay', ['duration' => '1 day']],
        ], [['trigger', 'x'], ['x', 'y'], ['y', 'x']]);
        $good = $this->answer([['trigger', 'trigger', ['event_name' => 'a']], ['x', 'delay', ['duration' => '1 day']]], [['trigger', 'x']]);

        $this->fakeAi($cycle, $good);
        $this->postJson('/api/automations/ai-draft', ['prompt' => 'wait a day'])->assertOk()->assertJsonCount(2, 'data.steps');
        $calls = app(AutomationAiDrafter::class)->calls;
        $this->assertCount(2, $calls);
        $last = end($calls[1]);
        $this->assertStringContainsString('rejected', $last['content']);

        $this->fakeAi($cycle, $cycle);
        $this->postJson('/api/automations/ai-draft', ['prompt' => 'wait a day'])->assertStatus(422)->assertJsonPath('error', 'ai_failed');
    }

    public function test_ai_draft_unavailable_without_a_key(): void
    {
        $this->postJson('/api/automations/ai-draft', ['prompt' => 'anything'])->assertStatus(503);
        $this->getJson('/api/auth/config')->assertJsonPath('automation_ai', false);
    }

    public function test_ai_schema_is_strict(): void
    {
        $schema = AutomationAiDrafter::schema();
        $this->assertFalse($schema['additionalProperties']);
        $this->assertFalse($schema['properties']['steps']['items']['additionalProperties']);
        $this->assertContains('condition', $schema['properties']['steps']['items']['properties']['type']['enum']);
    }
}
