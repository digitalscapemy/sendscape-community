<?php

namespace Tests\Feature;

use App\Http\Controllers\AuthController;
use App\Mail\SecurityAlert;
use App\Models\User;
use App\Services\TwoFactor;
use App\Support\TwoFactorChallenge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use OTPHP\TOTP;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function currentCode(string $secret, int $offsetSteps = 0): string
    {
        $totp = TOTP::createFromSecret($secret);
        $totp->setPeriod(TwoFactor::PERIOD);

        return $totp->at(now()->getTimestamp() + $offsetSteps * TwoFactor::PERIOD);
    }

    /** Enrol and confirm, returning [user, secret, recoveryCodes]. */
    private function enrol(User $user, string $password = 'password123'): array
    {
        Sanctum::actingAs($user);

        $secret = $this->postJson('/api/settings/two-factor', ['current_password' => $password])
            ->assertOk()
            ->json('data.secret');

        $codes = $this->postJson('/api/settings/two-factor/confirm', [
            'code' => $this->currentCode($secret),
        ])->assertOk()->json('recovery_codes');

        return [$user->fresh(), $secret, $codes];
    }

    private function as(?string $token): self
    {
        // The test client reuses one container, so a guard that already
        // resolved a user keeps returning it. See SessionsApiTest.
        $this->app['auth']->forgetGuards();

        return $token === null ? $this : $this->withToken($token);
    }

    // ---------------------------------------------------------------- enrol

    public function test_enrolling_requires_the_current_password(): void
    {
        $user = User::factory()->create(['password' => 'password123']);
        Sanctum::actingAs($user);

        $this->postJson('/api/settings/two-factor', ['current_password' => 'wrong'])
            ->assertStatus(422);

        $this->postJson('/api/settings/two-factor', ['current_password' => 'password123'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['secret', 'otpauth_url', 'qr']]);
    }

    public function test_the_qr_is_an_svg_data_uri(): void
    {
        $user = User::factory()->create(['password' => 'password123']);
        Sanctum::actingAs($user);

        $qr = $this->postJson('/api/settings/two-factor', ['current_password' => 'password123'])
            ->assertOk()
            ->json('data.qr');

        $this->assertStringStartsWith('data:image/svg+xml;base64,', $qr);
    }

    /**
     * A secret alone must never gate login, or an abandoned enrollment locks
     * the account out of its own dashboard.
     */
    public function test_an_unconfirmed_secret_does_not_gate_login(): void
    {
        $user = User::factory()->create(['password' => 'password123']);
        Sanctum::actingAs($user);

        $this->postJson('/api/settings/two-factor', ['current_password' => 'password123'])->assertOk();

        $this->as(null)->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])->assertOk()->assertJsonStructure(['token']);
    }

    public function test_a_wrong_confirmation_code_does_not_enable_it(): void
    {
        $user = User::factory()->create(['password' => 'password123']);
        Sanctum::actingAs($user);

        $this->postJson('/api/settings/two-factor', ['current_password' => 'password123'])->assertOk();

        $this->postJson('/api/settings/two-factor/confirm', ['code' => '000000'])
            ->assertStatus(422);

        $this->assertNull($user->fresh()->two_factor_confirmed_at);
    }

    public function test_confirming_enables_it_and_returns_eight_recovery_codes(): void
    {
        [$user, , $codes] = $this->enrol(User::factory()->create(['password' => 'password123']));

        $this->assertNotNull($user->two_factor_confirmed_at);
        $this->assertCount(8, $codes);
    }

    public function test_enrolling_again_while_on_is_refused(): void
    {
        [$user] = $this->enrol(User::factory()->create(['password' => 'password123']));

        Sanctum::actingAs($user);
        $this->postJson('/api/settings/two-factor', ['current_password' => 'password123'])
            ->assertStatus(409);
    }

    // ------------------------------------------------------------- secrecy

    public function test_the_secret_is_encrypted_at_rest(): void
    {
        [$user, $secret] = $this->enrol(User::factory()->create(['password' => 'password123']));

        $stored = DB::table('users')->where('id', $user->id)->value('two_factor_secret');

        $this->assertNotSame($secret, $stored);
        $this->assertStringNotContainsString($secret, (string) $stored);
    }

    public function test_neither_the_secret_nor_the_codes_appear_in_the_auth_response(): void
    {
        [$user, $secret, $codes] = $this->enrol(User::factory()->create(['password' => 'password123']));

        Sanctum::actingAs($user);
        $response = $this->getJson('/api/auth/me')->assertOk();

        $response->assertJsonPath('data.two_factor_enabled', true);
        $response->assertJsonMissingPath('data.two_factor_secret');
        $response->assertJsonMissingPath('data.two_factor_recovery_codes');
        $response->assertDontSee($secret);
        $response->assertDontSee($codes[0]);
    }

    // --------------------------------------------------------------- login

    public function test_login_stops_at_a_challenge_and_issues_no_token(): void
    {
        [$user] = $this->enrol(User::factory()->create(['password' => 'password123']));

        $this->as(null)->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])
            ->assertOk()
            ->assertJsonPath('two_factor', true)
            ->assertJsonMissingPath('token');
    }

    /**
     * THE regression.
     *
     * The tempting shortcut is to make the challenge a Sanctum token with a
     * '2fa:challenge' ability - but auth:sanctum does not check abilities, so
     * such a token would authenticate every dashboard route in the app. This
     * asserts the challenge id is not a credential at all.
     */
    public function test_the_challenge_id_is_not_a_credential(): void
    {
        [$user] = $this->enrol(User::factory()->create(['password' => 'password123']));

        $challenge = $this->as(null)->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])->json('challenge');

        $this->as($challenge)->getJson('/api/auth/me')->assertUnauthorized();
        $this->as($challenge)->getJson('/api/domains')->assertUnauthorized();
    }

    public function test_a_valid_code_exchanges_the_challenge_for_a_working_token(): void
    {
        [$user, $secret] = $this->enrol(User::factory()->create(['password' => 'password123']));

        // Confirming consumed that timestep, so reusing its code would be a
        // replay. Move to the next window, as any real sign-in would.
        $this->travel(TwoFactor::PERIOD + 1)->seconds();

        $challenge = $this->as(null)->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])->json('challenge');

        $token = $this->as(null)->postJson('/api/auth/two-factor-challenge', [
            'challenge' => $challenge,
            'code' => $this->currentCode($secret),
        ])->assertOk()->json('token');

        $this->as($token)->getJson('/api/auth/me')->assertOk();
    }

    /**
     * A code sniffed inside its own 30-second window must not work twice.
     */
    public function test_the_same_code_cannot_be_replayed(): void
    {
        [$user, $secret] = $this->enrol(User::factory()->create(['password' => 'password123']));

        $this->travel(TwoFactor::PERIOD + 1)->seconds();
        $code = $this->currentCode($secret);

        $first = $this->as(null)->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'password123',
        ])->json('challenge');

        $this->as(null)->postJson('/api/auth/two-factor-challenge', [
            'challenge' => $first, 'code' => $code,
        ])->assertOk();

        $second = $this->as(null)->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'password123',
        ])->json('challenge');

        $this->as(null)->postJson('/api/auth/two-factor-challenge', [
            'challenge' => $second, 'code' => $code,
        ])->assertStatus(422);
    }

    public function test_five_wrong_codes_destroy_the_challenge(): void
    {
        [$user, $secret] = $this->enrol(User::factory()->create(['password' => 'password123']));

        $challenge = $this->as(null)->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'password123',
        ])->json('challenge');

        for ($i = 0; $i < 5; $i++) {
            $this->as(null)->postJson('/api/auth/two-factor-challenge', [
                'challenge' => $challenge, 'code' => '000000',
            ])->assertStatus(422);
        }

        // The challenge itself is gone, so a leaked id cannot be walked for
        // the rest of its five minutes. Asserted on the state rather than on a
        // sixth request, which the per-challenge rate limiter would refuse
        // first - both defences are real, but only one of them is this one.
        $this->assertNull(TwoFactorChallenge::peek($challenge));

        // The account is untouched: a fresh challenge still works.
        $this->travel(TwoFactor::PERIOD + 1)->seconds();

        $fresh = $this->as(null)->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'password123',
        ])->json('challenge');

        $this->as(null)->postJson('/api/auth/two-factor-challenge', [
            'challenge' => $fresh, 'code' => $this->currentCode($secret),
        ])->assertOk();
    }

    public function test_wrong_codes_across_fresh_challenges_lock_the_account_and_tell_the_owner(): void
    {
        [$user, $secret] = $this->enrol(User::factory()->create(['password' => 'password123']));
        $login = fn () => $this->as(null)->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'password123',
        ])->json('challenge');

        // An attacker with the password opens a new challenge for every few guesses.
        for ($i = 0; $i < AuthController::TWO_FACTOR_MAX_FAILURES; $i++) {
            $this->travel(13)->seconds(); // stay under the per-challenge and per-IP limiters
            $this->as(null)->postJson('/api/auth/two-factor-challenge', [
                'challenge' => $login(), 'code' => '000000',
            ])->assertStatus(422);
        }

        Mail::assertQueued(SecurityAlert::class, fn ($m) => $m->event === 'security.two_factor_locked');
        $this->assertDatabaseHas('security_events', ['user_id' => $user->id, 'event' => 'two_factor.locked']);

        // Locked: even the RIGHT code is refused until the window passes.
        $this->travel(TwoFactor::PERIOD + 1)->seconds();
        $this->as(null)->postJson('/api/auth/two-factor-challenge', [
            'challenge' => $login(), 'code' => $this->currentCode($secret),
        ])->assertStatus(422)->assertJsonPath('errors.code.0', fn ($m) => str_contains($m, 'Too many wrong codes'));

        $this->travel(AuthController::TWO_FACTOR_LOCK_SECONDS + 1)->seconds();
        $this->as(null)->postJson('/api/auth/two-factor-challenge', [
            'challenge' => $login(), 'code' => $this->currentCode($secret),
        ])->assertOk();
    }

    public function test_an_unknown_challenge_looks_the_same_as_a_wrong_code(): void
    {
        $this->as(null)->postJson('/api/auth/two-factor-challenge', [
            'challenge' => 'not-a-real-challenge',
            'code' => '123456',
        ])->assertStatus(422)->assertJsonValidationErrors('code');
    }

    // ----------------------------------------------------- recovery codes

    public function test_a_recovery_code_signs_you_in_once(): void
    {
        [$user, , $codes] = $this->enrol(User::factory()->create(['password' => 'password123']));

        $challenge = $this->as(null)->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'password123',
        ])->json('challenge');

        $this->as(null)->postJson('/api/auth/two-factor-challenge', [
            'challenge' => $challenge, 'code' => $codes[0],
        ])->assertOk();

        $this->assertCount(7, $user->fresh()->two_factor_recovery_codes);

        // The same code is now dead.
        $again = $this->as(null)->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'password123',
        ])->json('challenge');

        $this->as(null)->postJson('/api/auth/two-factor-challenge', [
            'challenge' => $again, 'code' => $codes[0],
        ])->assertStatus(422);
    }

    public function test_regenerating_codes_kills_the_old_ones(): void
    {
        [$user, , $codes] = $this->enrol(User::factory()->create(['password' => 'password123']));

        Sanctum::actingAs($user);
        $fresh = $this->postJson('/api/settings/two-factor/recovery-codes/regenerate', [
            'current_password' => 'password123',
        ])->assertOk()->json('recovery_codes');

        $this->assertCount(8, $fresh);
        $this->assertEmpty(array_intersect($codes, $fresh));
    }

    // ------------------------------------------------------------- disable

    public function test_disabling_requires_the_password_and_clears_everything(): void
    {
        [$user] = $this->enrol(User::factory()->create(['password' => 'password123']));

        Sanctum::actingAs($user);
        $this->deleteJson('/api/settings/two-factor', ['current_password' => 'wrong'])
            ->assertStatus(422);

        $this->deleteJson('/api/settings/two-factor', ['current_password' => 'password123'])
            ->assertOk();

        $user->refresh();
        $this->assertNull($user->two_factor_secret);
        $this->assertNull($user->two_factor_recovery_codes);
        $this->assertNull($user->two_factor_confirmed_at);
        $this->assertFalse($user->hasTwoFactor());
    }

    /**
     * Turning protection ON with only a session is safe. Turning it OFF never
     * is - a Google-only account must prove it holds the authenticator.
     */
    public function test_a_password_less_account_enrols_with_the_session_but_disables_with_a_code(): void
    {
        $user = User::factory()->create(['password' => null, 'google_id' => 'g-1']);
        Sanctum::actingAs($user);

        $secret = $this->postJson('/api/settings/two-factor')->assertOk()->json('data.secret');
        $this->postJson('/api/settings/two-factor/confirm', ['code' => $this->currentCode($secret)])
            ->assertOk();

        // Session alone is not enough to switch it off.
        $this->deleteJson('/api/settings/two-factor')->assertStatus(422);

        $this->deleteJson('/api/settings/two-factor', [
            'code' => $this->currentCode($secret, 1),
        ])->assertOk();

        $this->assertFalse($user->fresh()->hasTwoFactor());
    }

    public function test_the_cli_escape_hatch_disables_it(): void
    {
        [$user] = $this->enrol(User::factory()->create(['password' => 'password123']));

        // Nothing is signed in on the command line; drop the guard the enrol
        // helper left behind or the row is attributed to that session.
        $this->app['auth']->forgetGuards();

        $this->artisan('user:two-factor:disable', ['email' => $user->email])->assertSuccessful();

        $this->assertFalse($user->fresh()->hasTwoFactor());
        $this->assertDatabaseHas('security_events', [
            'user_id' => $user->id,
            'event' => 'security.two_factor_disabled',
            'actor_type' => 'system',
        ]);
    }

    // ----------------------------------------------------------- superadmin

    public function test_operator_2fa_enforcement_is_off_by_default(): void
    {
        $operator = User::factory()->superadmin()->create();
        Sanctum::actingAs($operator);

        $this->getJson('/api/superadmin/stats')->assertOk();
    }

    public function test_operator_2fa_can_be_required(): void
    {
        config(['security.require_superadmin_2fa' => true]);

        $operator = User::factory()->superadmin()->create(['password' => 'password123']);
        Sanctum::actingAs($operator);

        $this->getJson('/api/superadmin/stats')->assertForbidden();

        [$enrolled] = $this->enrol($operator);
        Sanctum::actingAs($enrolled);

        $this->getJson('/api/superadmin/stats')->assertOk();
    }
}
