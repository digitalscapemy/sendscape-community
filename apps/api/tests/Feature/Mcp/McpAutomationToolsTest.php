<?php

namespace Tests\Feature\Mcp;

use App\Models\ApiKey;
use App\Models\User;

class McpAutomationToolsTest extends McpTestCase
{
    private User $user;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        [, $this->key] = ApiKey::mint($this->user, 'agent');
        $this->verifiedDomain($this->user);
    }

    private function use(string $tool, array $args = [])
    {
        return $this->callTool($this->key, $tool, $args)->assertOk();
    }

    public function test_an_agent_builds_enables_triggers_and_reads_an_automation(): void
    {
        $this->assertContains('create_automation', $this->toolNames($this->key));

        $id = $this->use('create_automation', [
            'name' => 'Welcome',
            'status' => 'enabled',
            'steps' => [
                ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 'user.created']],
                ['key' => 'hi', 'type' => 'send_email', 'config' => ['from' => 'hi@example.com', 'subject' => 'Hi {{event.name}}', 'html' => '<p>Hello</p>']],
            ],
            'connections' => [['from' => 'start', 'to' => 'hi']],
        ])->assertJsonPath('result.structuredContent.status', 'enabled')->json('result.structuredContent.id');

        $this->use('send_event', ['event' => 'user.created', 'email' => 'delivered@sandbox.sendscape.ai', 'payload' => ['name' => 'Ana']])
            ->assertJsonPath('result.structuredContent.name', 'user.created');

        $this->use('list_automations')->assertJsonPath('result.structuredContent.automations.0.id', $id);
        $this->use('get_automation', ['automation_id' => $id])->assertJsonPath('result.structuredContent.steps.1.key', 'hi');
        $this->use('list_automation_runs', ['automation_id' => $id])
            ->assertJsonPath('result.structuredContent.runs.0.status', 'completed');

        $this->use('update_automation', ['automation_id' => $id, 'name' => 'Renamed'])
            ->assertJsonPath('result.structuredContent.name', 'Renamed');
        $this->use('stop_automation', ['automation_id' => $id])->assertJsonPath('result.structuredContent.status', 'disabled');

        // Enabling with an unfinished step is refused in words.
        $this->use('create_automation', ['name' => 'Broken', 'status' => 'enabled'])
            ->assertJsonPath('result.isError', true);

        $foreign = User::factory()->create()->automations()->create(['name' => 'theirs']);
        $this->use('get_automation', ['automation_id' => $foreign->id])->assertJsonPath('result.isError', true);
    }
}
