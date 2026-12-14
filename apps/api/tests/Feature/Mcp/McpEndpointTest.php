<?php

namespace Tests\Feature\Mcp;

use App\Models\ApiKey;
use App\Models\InboundEmail;
use App\Models\SendLog;
use App\Models\User;

/**
 * POST /mcp with an ss_ API key - the headless path (Claude Code, agents,
 * config files) - plus the refusals shared with the OAuth path.
 */
class McpEndpointTest extends McpTestCase
{
    public function test_no_token_is_a_json_401_pointing_at_discovery(): void
    {
        // No Accept header, like a bare client: still JSON, never a redirect.
        $response = $this->call('POST', '/mcp', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"jsonrpc":"2.0","id":1,"method":"tools/list"}');

        $response->assertUnauthorized();
        $this->assertStringContainsString('oauth-protected-resource', (string) $response->headers->get('WWW-Authenticate'));
    }

    public function test_a_dashboard_sanctum_token_is_not_an_mcp_credential(): void
    {
        $user = User::factory()->create();
        $sanctum = $user->createToken('dashboard')->plainTextToken;

        $this->mcp($sanctum, 'tools/list')->assertUnauthorized();
    }

    public function test_invalid_and_expired_keys_get_their_own_codes(): void
    {
        $this->mcp('ss_nope_nope_nope', 'tools/list')->assertUnauthorized()->assertJsonPath('error', 'invalid_api_key');

        $user = User::factory()->create();
        [$key, $plaintext] = ApiKey::mint($user, 'old', expiresInDays: 30);
        $key->forceFill(['expires_at' => now()->subDay()])->save();

        $this->mcp($plaintext, 'tools/list')->assertUnauthorized()->assertJsonPath('error', 'expired_api_key');
    }

    public function test_a_full_access_key_sees_every_tool_and_sends_as_its_owner(): void
    {
        $user = User::factory()->create();
        [, $plaintext] = ApiKey::mint($user, 'agent');

        $tools = $this->toolNames($plaintext);
        $this->assertCount(46, $tools);
        $this->assertContains('send_broadcast', $tools);
        $this->assertContains('create_webhook', $tools);
        $this->assertContains('list_received_emails', $tools);

        $this->callTool($plaintext, 'send_email', [
            'from' => 'onboarding@sendscape.ai',
            'to' => ['delivered@sandbox.sendscape.ai'],
            'subject' => 'Hi from MCP',
            'text' => 'Hello',
        ])->assertOk()->assertJsonPath('result.isError', false);

        $log = SendLog::where('user_id', $user->id)->sole();
        $this->assertSame('Hi from MCP', $log->subject);
    }

    public function test_a_sending_only_key_sees_only_the_send_tools(): void
    {
        $user = User::factory()->create();
        [, $plaintext] = ApiKey::mint($user, 'sender', ApiKey::PERMISSION_SENDING);

        $this->assertEqualsCanonicalizing(['send_email', 'send_batch_emails', 'show_upload_box', 'create_upload', 'get_upload', 'upload_from_url'], $this->toolNames($plaintext));

        // Hidden is also refused, not just unlisted.
        $this->callTool($plaintext, 'list_contacts')->assertJsonPath('error.code', -32602);
    }

    public function test_a_domain_bound_key_cannot_send_from_another_verified_domain(): void
    {
        $user = User::factory()->create();
        $bound = $this->verifiedDomain($user, 'one.com');
        $this->verifiedDomain($user, 'two.com');
        [, $plaintext] = ApiKey::mint($user, 'bound', domainId: $bound->id);

        $this->callTool($plaintext, 'send_email', [
            'from' => 'hi@two.com', 'to' => ['a@dest.com'], 'subject' => 'x', 'text' => 'y',
        ])->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertSee('key_domain_mismatch');

        $this->callTool($plaintext, 'send_email', [
            'from' => 'hi@one.com', 'to' => ['a@dest.com'], 'subject' => 'x', 'text' => 'y',
        ])->assertOk()->assertJsonPath('result.isError', false);
    }

    public function test_a_domain_bound_key_is_confined_to_its_domain(): void
    {
        $user = User::factory()->create();
        $one = $this->verifiedDomain($user, 'one.com');
        $two = $this->verifiedDomain($user, 'two.com');
        [, $plaintext] = ApiKey::mint($user, 'bound', domainId: $one->id);

        foreach ([$one, $two] as $domain) {
            InboundEmail::create([
                'user_id' => $user->id, 'domain_id' => $domain->id, 'domain' => $domain->domain,
                'ses_message_id' => "ses-{$domain->domain}", 'status' => 'received',
                'from_address' => 'someone@outside.test', 'to' => ["hello@{$domain->domain}"],
                'recipients' => ["hello@{$domain->domain}"], 'subject' => "for {$domain->domain}",
                'received_at' => now(),
            ]);
        }
        $foreign = InboundEmail::where('domain_id', $two->id)->sole();

        // Account-wide tools (broadcasts carry their own From) are out of reach.
        $this->assertNotContains('send_broadcast', $this->toolNames($plaintext));
        $this->assertNotContains('create_automation', $this->toolNames($plaintext));
        $this->assertNotContains('create_webhook', $this->toolNames($plaintext));
        $this->assertContains('send_email', $this->toolNames($plaintext));

        // Received mail of the account's OTHER domain is invisible.
        $this->callTool($plaintext, 'list_received_emails')->assertOk()
            ->assertSee('for one.com')->assertDontSee('for two.com');
        $this->callTool($plaintext, 'get_received_email', ['id' => $foreign->id])->assertOk()
            ->assertJsonPath('result.isError', true);
    }

    public function test_a_domain_bound_key_reads_only_its_own_domains_sent_mail(): void
    {
        $user = User::factory()->create();
        $one = $this->verifiedDomain($user, 'one.com');
        $two = $this->verifiedDomain($user, 'two.com');
        [, $plaintext] = ApiKey::mint($user, 'bound', domainId: $one->id);

        foreach ([$one, $two] as $domain) {
            SendLog::create([
                'user_id' => $user->id, 'domain_id' => $domain->id, 'from_address' => "hi@{$domain->domain}",
                'to_address' => 'c@d.com', 'subject' => "sent from {$domain->domain}", 'channel' => 'api', 'status' => 'delivered',
            ]);
        }
        $foreign = SendLog::where('domain_id', $two->id)->sole();

        $this->callTool($plaintext, 'list_emails')->assertOk()
            ->assertSee('sent from one.com')->assertDontSee('sent from two.com');
        $this->callTool($plaintext, 'get_email', ['id' => $foreign->id])
            ->assertJsonPath('result.isError', true)->assertSee('Not found');

        // An unbound key still reads the whole account.
        [, $unbound] = ApiKey::mint($user, 'unbound');
        $this->callTool($unbound, 'list_emails')->assertSee('sent from one.com')->assertSee('sent from two.com');
        $this->callTool($unbound, 'get_email', ['id' => $foreign->id])->assertJsonPath('result.isError', false);
    }

    public function test_suspended_and_unverified_accounts_are_refused(): void
    {
        $suspended = User::factory()->create();
        [, $a] = ApiKey::mint($suspended, 'a');
        $suspended->forceFill(['suspended_at' => now()])->save();

        $this->mcp($a, 'tools/list')->assertForbidden()->assertJsonPath('error', 'account_suspended');

        $unverified = User::factory()->unverified()->create();
        [, $b] = ApiKey::mint($unverified, 'b');

        $this->mcp($b, 'tools/list')->assertForbidden()->assertJsonPath('error', 'email_unverified');
    }

    public function test_tools_never_reach_another_account(): void
    {
        $mine = User::factory()->create();
        $theirs = User::factory()->create();
        [, $plaintext] = ApiKey::mint($mine, 'agent');

        $foreignLog = SendLog::create([
            'user_id' => $theirs->id, 'from_address' => 'a@b.com', 'to_address' => 'c@d.com',
            'subject' => 'secret', 'channel' => 'api', 'status' => 'delivered',
        ]);
        $foreignContact = $theirs->contacts()->create(['email' => 'x@y.com']);

        $this->callTool($plaintext, 'get_email', ['id' => $foreignLog->id])
            ->assertJsonPath('result.isError', true)->assertSee('Not found');
        $this->callTool($plaintext, 'update_contact', ['contact_id' => $foreignContact->id, 'first_name' => 'Hacked'])
            ->assertJsonPath('result.isError', true)->assertSee('Not found');
        $this->callTool($plaintext, 'delete_contact', ['contact_id' => $foreignContact->id, 'confirm' => true])
            ->assertJsonPath('result.isError', true);

        $this->assertNull($foreignContact->fresh()->first_name);
        $this->callTool($plaintext, 'list_emails')->assertJsonPath('result.structuredContent.data', []);
    }
}
