<?php

namespace Tests\Feature\Mcp;

use App\Models\ApiKey;
use App\Models\SendLog;
use App\Models\User;

/** The send log's Source column: which door a send came through. */
class SendChannelTest extends McpTestCase
{
    protected function message(string $subject): array
    {
        return ['from' => 'hi@example.com', 'to' => ['dest@example.com'], 'subject' => $subject, 'text' => 'Hello'];
    }

    public function test_each_door_writes_its_own_channel(): void
    {
        $user = User::factory()->create();
        $this->verifiedDomain($user);
        [, $key] = ApiKey::mint($user, 'agent');

        $this->flushHeaders();
        $this->withToken($key)->postJson('/v1/emails', $this->message('plain api'))->assertStatus(202);

        $this->flushHeaders();
        $this->withToken($key)->withHeaders(['User-Agent' => 'sendscape-mcp/0.1.0'])
            ->postJson('/v1/emails', $this->message('local mcp'))->assertStatus(202);

        $this->flushHeaders();
        $this->withToken($key)->withHeaders(['User-Agent' => 'sendscape-mcp/0.1.0'])
            ->postJson('/v1/emails/batch', [$this->message('local mcp batch')])->assertOk();

        $this->callTool($key, 'send_email', $this->message('hosted mcp'))->assertOk()->assertJsonPath('result.isError', false);
        $this->callTool($key, 'send_batch_emails', ['emails' => [$this->message('hosted mcp batch')]])->assertOk()->assertJsonPath('result.isError', false);

        $channels = SendLog::where('user_id', $user->id)->pluck('channel', 'subject')->all();
        $this->assertSame([
            'plain api' => 'api',
            'local mcp' => 'mcp',
            'local mcp batch' => 'mcp',
            'hosted mcp' => 'mcp',
            'hosted mcp batch' => 'mcp',
        ], $channels);
    }
}
