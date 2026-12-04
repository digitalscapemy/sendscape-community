<?php

namespace Tests\Feature\Mcp;

use App\Mail\SecurityAlert;
use App\Models\McpConnection;
use App\Models\Membership;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/**
 * The OAuth path a claude.ai / ChatGPT / Cursor connector walks: discovery,
 * dynamic client registration, sign-in (in the SPA, handed off to the API
 * host), consent with an account picker, code exchange, then /mcp.
 */
class McpOAuthFlowTest extends McpTestCase
{
    private const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

    private function registerClient(string $redirect = self::CALLBACK)
    {
        return $this->postJson('/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => [$redirect],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ]);
    }

    /** @return array{0:string,1:string} [authorize query string, PKCE verifier] */
    private function authorizeQuery(string $clientId): array
    {
        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return [http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => self::CALLBACK,
            'response_type' => 'code',
            'scope' => 'mcp:use',
            'state' => 'xyz',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]), $verifier];
    }

    private function member(User $person, User $account, string $role): Membership
    {
        $membership = new Membership;
        $membership->forceFill([
            'account_user_id' => $account->id,
            'member_user_id' => $person->id,
            'role' => $role,
            'status' => Membership::STATUS_ACTIVE,
            'accepted_at' => now(),
        ])->save();

        return $membership;
    }

    /** The nonce /oauth/login puts in this browser's session and hands the SPA. */
    private function startSignIn(): string
    {
        $location = (string) $this->get('/oauth/login')->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $q);

        return $q['n'];
    }

    private function handoffUrl(User $user, string $nonce): string
    {
        Sanctum::actingAs($user);
        $url = $this->postJson('/api/mcp/handoff', ['nonce' => $nonce])->assertOk()->json('url');
        app('auth')->forgetGuards();

        return $url;
    }

    /** Sign in through the SPA handoff; returns where the API host sent us next. */
    private function signInViaHandoff(User $user): string
    {
        $url = $this->handoffUrl($user, $this->startSignIn());

        return (string) $this->get($url)->assertRedirect()->headers->get('Location');
    }

    /**
     * Run the browser half up to the code, approving $account.
     *
     * @return array{0:string,1:string} [access token, client id]
     */
    private function connect(User $user, User $account): array
    {
        $clientId = $this->registerClient()->json('client_id');
        [$query, $verifier] = $this->authorizeQuery($clientId);

        $this->get("/oauth/authorize?{$query}")->assertRedirect(route('login'));
        $this->signInViaHandoff($user);

        $consent = $this->get("/oauth/authorize?{$query}")->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY'); // no clickjacking the Connect button
        preg_match('/name="auth_token" value="([^"]+)"/', $consent->getContent(), $m);

        $location = $this->post('/oauth/approve', ['auth_token' => $m[1], 'account' => $account->id])
            ->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(self::CALLBACK, $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);

        $token = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::CALLBACK,
            'code_verifier' => $verifier,
            'code' => $params['code'],
        ])->assertOk()->json('access_token');

        return [$token, $clientId];
    }

    public function test_discovery_advertises_the_api_host_endpoints(): void
    {
        $this->getJson('/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertJsonPath('authorization_endpoint', url('/oauth/authorize'))
            ->assertJsonPath('token_endpoint', url('/oauth/token'))
            ->assertJsonPath('registration_endpoint', url('/oauth/register'))
            ->assertJsonPath('scopes_supported', ['mcp:use']);

        $this->getJson('/.well-known/oauth-protected-resource')->assertOk();
    }

    public function test_registration_only_accepts_allowlisted_redirects(): void
    {
        $this->registerClient()->assertSuccessful()->assertJsonStructure(['client_id']);
        $this->registerClient('https://evil.example/callback')->assertStatus(400);
        $this->assertNotContains('*', config('mcp.redirect_domains'));
    }

    public function test_a_signed_out_person_is_sent_to_the_spa_to_sign_in(): void
    {
        $location = (string) $this->get('/oauth/login')->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith(rtrim(config('app.frontend_url'), '/').'/oauth/continue?n=', $location);
    }

    public function test_a_handoff_link_works_once(): void
    {
        $user = User::factory()->create();
        $url = $this->handoffUrl($user, $this->startSignIn());

        $this->get($url)->assertRedirect(route('mcp.oauth.done'));
        $this->assertAuthenticatedAs($user, 'web');

        auth('web')->logout();
        $this->get($url)->assertStatus(410);
    }

    public function test_a_handoff_link_minted_elsewhere_cannot_sign_this_browser_in(): void
    {
        // Login CSRF: the attacker starts the flow in THEIR browser and mails
        // the victim the resulting link.
        $attacker = User::factory()->create();
        $attackerNonce = $this->startSignIn();
        $url = $this->handoffUrl($attacker, $attackerNonce);

        // The victim's browser: a fresh session that never held that nonce.
        $this->flushSession();
        $this->startSignIn();

        $this->get($url)->assertStatus(410);
        $this->assertGuest('web');
    }

    public function test_two_people_on_the_same_client_do_not_touch_each_others_connection(): void
    {
        $alice = User::factory()->create(['name' => 'alice']);
        $bob = User::factory()->create(['name' => 'bob']);
        [$aliceToken, $clientId] = $this->connect($alice, $alice);

        // Bob holds his own connection + token on the same (public) client id.
        // Built directly: in-process, Passport's authorize controller keeps
        // the first browser's guard, so a second consent here would not be a
        // genuinely separate browser.
        $bobConnection = McpConnection::create([
            'oauth_client_id' => $clientId, 'user_id' => $bob->id, 'account_user_id' => $bob->id,
        ]);
        DB::table('oauth_access_tokens')->insert([
            'id' => 'bob-token', 'user_id' => $bob->id, 'client_id' => $clientId, 'name' => null,
            'scopes' => '["mcp:use"]', 'revoked' => false, 'created_at' => now(), 'updated_at' => now(),
            'expires_at' => now()->addDay(),
        ]);
        $this->assertSame(2, McpConnection::where('oauth_client_id', $clientId)->count());

        app('auth')->forgetGuards();
        Sanctum::actingAs($bob);
        $this->deleteJson("/api/mcp-connections/{$bobConnection->id}")->assertOk();

        $this->assertTrue((bool) DB::table('oauth_access_tokens')->where('id', 'bob-token')->value('revoked'));
        $this->assertFalse((bool) DB::table('oauth_clients')->where('id', $clientId)->value('revoked'));

        // Alice is untouched and still acts on her own account.
        $this->callTool($aliceToken, 'get_account_overview')
            ->assertOk()
            ->assertJsonPath('result.structuredContent.account.name', 'alice');
    }

    public function test_full_flow_on_the_persons_own_account(): void
    {
        $user = User::factory()->create(['name' => 'alice']);
        [$token, $clientId] = $this->connect($user, $user);

        $this->callTool($token, 'get_account_overview')
            ->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.account.name', 'alice')
            ->assertJsonPath('result.structuredContent.connected_as', Roles::OWNER);

        $connection = McpConnection::sole();
        $this->assertSame($clientId, $connection->oauth_client_id);
        $this->assertSame($user->id, $connection->account_user_id);
        Mail::assertQueued(SecurityAlert::class, fn ($m) => $m->event === 'security.mcp_connected');
    }

    public function test_a_member_connects_to_a_team_account_with_their_role(): void
    {
        $owner = User::factory()->create(['name' => 'acme']);
        $viewer = User::factory()->create(['name' => 'bob']);
        $this->member($viewer, $owner, Roles::VIEWER);

        [$token] = $this->connect($viewer, $owner);

        $this->callTool($token, 'get_account_overview')
            ->assertJsonPath('result.structuredContent.account.name', 'acme')
            ->assertJsonPath('result.structuredContent.connected_as', Roles::VIEWER);

        // A viewer reads but never writes, and has no contacts.read.
        $tools = $this->toolNames($token);
        $this->assertContains('list_emails', $tools);
        $this->assertNotContains('send_email', $tools);
        $this->assertNotContains('list_contacts', $tools);
        $this->assertNotContains('create_broadcast', $tools);
    }

    public function test_an_account_you_do_not_belong_to_cannot_be_picked(): void
    {
        $stranger = User::factory()->create(['name' => 'Stranger Co']);
        $user = User::factory()->create(['name' => 'alice']);

        $clientId = $this->registerClient()->json('client_id');
        [$query] = $this->authorizeQuery($clientId);
        $this->get("/oauth/authorize?{$query}");
        $this->signInViaHandoff($user);
        $consent = $this->get("/oauth/authorize?{$query}")->assertOk()->assertDontSee('Stranger Co');
        preg_match('/name="auth_token" value="([^"]+)"/', $consent->getContent(), $m);

        $this->post('/oauth/approve', ['auth_token' => $m[1], 'account' => $stranger->id])
            ->assertSessionHasErrors('account');
        $this->assertSame(0, McpConnection::count());
    }

    public function test_removing_the_membership_cuts_the_assistant_off(): void
    {
        $owner = User::factory()->create(['name' => 'acme']);
        $member = User::factory()->create(['name' => 'bob']);
        $membership = $this->member($member, $owner, Roles::VIEWER);

        [$token] = $this->connect($member, $owner);
        $this->mcp($token, 'tools/list')->assertOk();

        $membership->delete();

        $this->mcp($token, 'tools/list')->assertForbidden()->assertJsonPath('error', 'account_forbidden');
    }

    public function test_disconnecting_in_the_dashboard_revokes_the_token(): void
    {
        $user = User::factory()->create(['name' => 'alice']);
        [$token] = $this->connect($user, $user);
        $this->mcp($token, 'tools/list')->assertOk();

        app('auth')->forgetGuards();
        Sanctum::actingAs($user);
        $this->getJson('/api/mcp-connections')
            ->assertOk()
            ->assertJsonPath('data.0.client_name', 'Claude')
            ->assertJsonPath('endpoint', rtrim(config('app.url'), '/').'/mcp');

        $id = McpConnection::sole()->id;
        $this->deleteJson("/api/mcp-connections/{$id}")->assertOk();

        $this->assertSame(0, McpConnection::count());
        $this->mcp($token, 'tools/list')->assertUnauthorized();
    }

    public function test_signing_out_other_sessions_also_cuts_off_mcp(): void
    {
        // Taking an account back must not leave a stolen session's assistant
        // connected for the 30-day life of its refresh token.
        $user = User::factory()->create(['name' => 'alice']);
        [$token] = $this->connect($user, $user);
        $this->mcp($token, 'tools/list')->assertOk();

        app('auth')->forgetGuards();
        Sanctum::actingAs($user);
        $this->postJson('/api/settings/sessions/revoke-others')->assertOk()
            ->assertJsonPath('data.disconnected_ai_apps', ['Claude']);

        $this->assertSame(0, McpConnection::count());
        $this->assertSame(0, DB::table('oauth_access_tokens')->where('revoked', false)->count());
        $this->assertSame(0, DB::table('oauth_refresh_tokens')->where('revoked', false)->count());
        $this->mcp($token, 'tools/list')->assertUnauthorized();
    }

    public function test_changing_the_password_also_cuts_off_mcp(): void
    {
        $user = User::factory()->create(['name' => 'alice', 'password' => 'old-password-1']);
        [$token] = $this->connect($user, $user);

        app('auth')->forgetGuards();
        Sanctum::actingAs($user);
        $this->putJson('/api/settings/password', [
            'current_password' => 'old-password-1',
            'password' => 'new-password-2', 'password_confirmation' => 'new-password-2',
        ])->assertOk()->assertJsonPath('disconnected_ai_apps', ['Claude']);

        $this->mcp($token, 'tools/list')->assertUnauthorized();

        // The person is told, in the alert email, which assistants to reconnect.
        Mail::assertQueued(SecurityAlert::class, fn (SecurityAlert $mail) => $mail->event === 'security.password_changed'
            && $mail->templateVars()['mcp_apps'] === 'Claude');
    }
}
