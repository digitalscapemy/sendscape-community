<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Uses withToken(), never Sanctum::actingAs().
 *
 * actingAs binds a TransientToken, which has NO id - so currentAccessToken()->id
 * is null and every "is this the current session" assertion would silently pass
 * for the wrong reason. The same trap is already documented in
 * SettingsController::updatePassword.
 */
class SessionsApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function signIn(User $user, string $agent = 'Mozilla/5.0 (Windows NT 10.0) Chrome/120'): string
    {
        return $this->as(null)
            ->withHeaders(['User-Agent' => $agent])
            ->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'password123',
            ])->assertOk()->json('token');
    }

    /**
     * Send the next request as this token.
     *
     * forgetGuards is the point: the test client reuses one container across
     * requests, so a guard that already resolved a user keeps returning it and
     * a later Authorization header is ignored. Production has no such problem -
     * every request builds its own container - but without this the assertions
     * here would pass or fail for entirely the wrong reason.
     */
    private function as(?string $token): self
    {
        $this->app['auth']->forgetGuards();

        return $token === null ? $this : $this->withToken($token);
    }

    public function test_the_endpoints_require_authentication(): void
    {
        $this->getJson('/api/settings/sessions')->assertUnauthorized();
        $this->postJson('/api/settings/sessions/revoke-others')->assertUnauthorized();
    }

    public function test_sessions_are_listed_with_their_origin(): void
    {
        $user = User::factory()->create(['password' => 'password123']);
        $token = $this->signIn($user);

        $sessions = $this->as($token)
            ->getJson('/api/settings/sessions')
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $sessions);
        $this->assertSame('Chrome on Windows', $sessions[0]['label']);
        $this->assertNotNull($sessions[0]['ip_address']);
        $this->assertTrue($sessions[0]['current']);
    }

    public function test_only_dashboard_tokens_are_listed(): void
    {
        $user = User::factory()->create(['password' => 'password123']);
        $token = $this->signIn($user);

        // A future API-scoped personal token must not show up in a list whose
        // buttons say "sign out of this device".
        $user->createToken('some-integration');

        $this->as($token)
            ->getJson('/api/settings/sessions')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_another_session_can_be_revoked(): void
    {
        $user = User::factory()->create(['password' => 'password123']);
        $mine = $this->signIn($user, 'Mozilla/5.0 (Macintosh) Safari/17');
        $other = $this->signIn($user, 'Mozilla/5.0 (iPhone) Safari/17');

        $otherId = $this->as($mine)
            ->getJson('/api/settings/sessions')
            ->json('data.*.id');

        $target = collect($this->as($mine)->getJson('/api/settings/sessions')->json('data'))
            ->firstWhere('current', false);

        $this->as($mine)
            ->deleteJson('/api/settings/sessions/'.$target['id'])
            ->assertOk()
            ->assertJsonPath('signed_out', false);

        // Revocation is immediate: Sanctum reads the token from the database
        // on every request, so the killed session dies on its next call.
        $this->as($other)->getJson('/api/auth/me')->assertUnauthorized();
        $this->as($mine)->getJson('/api/auth/me')->assertOk();

        $this->assertNotEmpty($otherId);
    }

    public function test_a_session_belonging_to_someone_else_cannot_be_revoked(): void
    {
        $mine = User::factory()->create(['password' => 'password123']);
        $theirs = User::factory()->create(['password' => 'password123']);

        $myToken = $this->signIn($mine);
        $theirToken = $this->signIn($theirs);

        $theirId = $this->as($theirToken)
            ->getJson('/api/settings/sessions')
            ->json('data.0.id');

        $this->as($myToken)
            ->deleteJson('/api/settings/sessions/'.$theirId)
            ->assertNotFound();

        $this->as($theirToken)->getJson('/api/auth/me')->assertOk();
    }

    public function test_signing_yourself_out_is_allowed_and_flagged(): void
    {
        $user = User::factory()->create(['password' => 'password123']);
        $token = $this->signIn($user);

        $id = $this->as($token)->getJson('/api/settings/sessions')->json('data.0.id');

        $this->as($token)
            ->deleteJson('/api/settings/sessions/'.$id)
            ->assertOk()
            ->assertJsonPath('signed_out', true);

        $this->as($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_revoke_others_keeps_the_current_session(): void
    {
        $user = User::factory()->create(['password' => 'password123']);
        $mine = $this->signIn($user);
        $a = $this->signIn($user, 'Mozilla/5.0 (iPhone) Safari/17');
        $b = $this->signIn($user, 'Mozilla/5.0 (X11; Linux) Firefox/120');

        $this->as($mine)
            ->postJson('/api/settings/sessions/revoke-others')
            ->assertOk()
            ->assertJsonPath('data.revoked', 2);

        $this->as($mine)->getJson('/api/auth/me')->assertOk();
        $this->as($a)->getJson('/api/auth/me')->assertUnauthorized();
        $this->as($b)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_session_revocations_are_audited(): void
    {
        $user = User::factory()->create(['password' => 'password123']);
        $token = $this->signIn($user);

        $this->as($token)->postJson('/api/settings/sessions/revoke-others')->assertOk();

        $this->assertDatabaseHas('security_events', [
            'user_id' => $user->id,
            'event' => 'session.revoked_others',
        ]);
    }

    public function test_an_unknown_user_agent_still_gets_a_label(): void
    {
        $user = User::factory()->create(['password' => 'password123']);
        $token = $this->signIn($user, 'curl/8.4.0');

        $this->as($token)
            ->getJson('/api/settings/sessions')
            ->assertOk()
            ->assertJsonPath('data.0.label', 'Unknown device');
    }
}
