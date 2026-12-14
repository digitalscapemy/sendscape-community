<?php

namespace Tests\Feature\Mcp;

use App\Models\ApiKey;
use App\Models\Broadcast;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/**
 * L12: MCP send_test_broadcast and the dashboard POST /broadcasts/{id}/test
 * share ONE rate-limit bucket per person (6/min, 30/hour). They used to key
 * differently (raw vs the md5 ThrottleRequests uses), which doubled the cap.
 */
class McpTestBroadcastRateLimitTest extends McpTestCase
{
    private User $user;

    private string $key;

    private Broadcast $broadcast;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        [, $this->key] = ApiKey::mint($this->user, 'agent');
        $this->verifiedDomain($this->user);
        $this->broadcast = $this->user->broadcasts()->create([
            'from_address' => 'news@example.com', 'subject' => 'Hello', 'html' => '<p>Hi {{first_name|there}}</p>',
            'editor_mode' => 'html', 'audience_type' => 'all',
        ]);
    }

    private function mcpTest()
    {
        return $this->callTool($this->key, 'send_test_broadcast', [
            'broadcast_id' => $this->broadcast->id, 'to' => ['delivered@sandbox.sendscape.ai'],
        ])->assertOk();
    }

    public function test_dashboard_test_sends_use_up_the_mcp_bucket(): void
    {
        Sanctum::actingAs($this->user);
        for ($i = 0; $i < 6; $i++) {
            $this->postJson("/api/broadcasts/{$this->broadcast->id}/test", ['to' => ['delivered@sandbox.sendscape.ai']])
                ->assertStatus(200);
        }
        app('auth')->forgetGuards();

        $this->mcpTest()->assertJsonPath('result.isError', true)->assertSee('Too many test sends');
    }

    public function test_mcp_test_sends_use_up_the_dashboard_bucket(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->mcpTest()->assertJsonPath('result.isError', false);
        }

        app('auth')->forgetGuards();
        $this->flushHeaders();
        Sanctum::actingAs($this->user);
        $this->postJson("/api/broadcasts/{$this->broadcast->id}/test", ['to' => ['delivered@sandbox.sendscape.ai']])
            ->assertStatus(429);
    }
}
