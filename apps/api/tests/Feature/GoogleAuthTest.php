<?php

namespace Tests\Feature;

use App\Mail\VerifyEmailMail;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

class GoogleAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.google.client_id' => null,
            'services.google.client_secret' => null,
            'services.google.redirect' => null,
        ]);
    }

    protected function configureViaDb(bool $enabled = true): void
    {
        Setting::set('google.client_id', 'db-id.apps.googleusercontent.com');
        Setting::set('google.client_secret', 'db-secret');
        Setting::set('google.enabled', $enabled ? '1' : '0');
    }

    /**
     * Swap the Socialite provider for a mock so no real Google call happens.
     */
    protected function mockProvider(): Mockery\MockInterface
    {
        $provider = Mockery::mock(GoogleProvider::class);
        Socialite::shouldReceive('buildProvider')->andReturn($provider);

        return $provider;
    }

    protected function socialiteUser(array $attributes = []): SocialiteUser
    {
        return (new SocialiteUser)->map($attributes + [
            'id' => 'google-uid-123',
            'name' => 'Aina Zulkifli',
            'nickname' => null,
            'email' => 'aina@example.com',
            'avatar' => 'https://lh3.googleusercontent.com/a/photo',
        ]);
    }

    /*
    |----------------------------------------------------------------------
    | GET /api/auth/config
    |----------------------------------------------------------------------
    */

    public function test_config_is_public_and_false_when_unconfigured(): void
    {
        $this->getJson('/api/auth/config')
            ->assertOk()
            ->assertExactJson(['google' => false, 'github' => false, 'signups' => true, 'automation_ai' => false, 'turnstile_site_key' => null]);
    }

    public function test_config_true_when_configured_via_db(): void
    {
        $this->configureViaDb();

        $this->getJson('/api/auth/config')->assertOk()->assertExactJson(['google' => true, 'github' => false, 'signups' => true, 'automation_ai' => false, 'turnstile_site_key' => null]);
    }

    public function test_config_true_with_env_only_credentials(): void
    {
        config([
            'services.google.client_id' => 'env-id',
            'services.google.client_secret' => 'env-secret',
        ]);

        $this->getJson('/api/auth/config')->assertOk()->assertExactJson(['google' => true, 'github' => false, 'signups' => true, 'automation_ai' => false, 'turnstile_site_key' => null]);
    }

    public function test_db_disable_wins_over_env_credentials(): void
    {
        config([
            'services.google.client_id' => 'env-id',
            'services.google.client_secret' => 'env-secret',
        ]);
        Setting::set('google.enabled', '0');

        $this->getJson('/api/auth/config')->assertOk()->assertExactJson(['google' => false, 'github' => false, 'signups' => true, 'automation_ai' => false, 'turnstile_site_key' => null]);
    }

    /*
    |----------------------------------------------------------------------
    | GET /api/auth/google/redirect
    |----------------------------------------------------------------------
    */

    public function test_redirect_is_404_when_unavailable(): void
    {
        $this->getJson('/api/auth/google/redirect')->assertStatus(404);
    }

    public function test_redirect_returns_consent_url_when_available(): void
    {
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('redirect')->andReturn(new RedirectResponse('https://accounts.google.com/o/oauth2/auth?fake=1'));

        $this->getJson('/api/auth/google/redirect')
            ->assertOk()
            ->assertJson(['url' => 'https://accounts.google.com/o/oauth2/auth?fake=1']);
    }

    /*
    |----------------------------------------------------------------------
    | GET /api/auth/google/callback
    |----------------------------------------------------------------------
    */

    public function test_callback_creates_a_new_user_and_redirects_with_token(): void
    {
        Mail::fake();
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn($this->socialiteUser());

        $response = $this->get('/api/auth/google/callback'.$this->signupState());

        $user = User::where('email', 'aina@example.com')->first();
        $this->assertNotNull($user);
        $this->assertSame('google-uid-123', $user->google_id);
        $this->assertSame('https://lh3.googleusercontent.com/a/photo', $user->avatar);
        // Google does not skip the emailed code - the gate holds them until it is entered.
        $this->assertNull($user->email_verified_at);
        Mail::assertQueued(VerifyEmailMail::class, 1);
        $this->assertNull($user->password);

        $frontend = rtrim(config('app.frontend_url'), '/');
        $location = $response->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith("{$frontend}/auth/callback?token=", $location);
    }

    public function test_login_button_never_creates_an_account(): void
    {
        Mail::fake();
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn($this->socialiteUser());

        // No state at all: the login page's button.
        $location = $this->get('/api/auth/google/callback')->assertRedirect()->headers->get('Location');

        $this->assertStringEndsWith('/register?error=no-account', $location);
        $this->assertFalse(User::where('email', 'aina@example.com')->exists());
        Mail::assertNothingQueued();
    }

    public function test_login_state_without_signup_flag_still_cannot_create(): void
    {
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn($this->socialiteUser());

        // A state carrying only attribution (what the login page may send).
        $state = Crypt::encryptString(json_encode(['attr' => ['last' => ['landing' => '/']], 'at' => now()->timestamp]));

        $location = $this->get('/api/auth/google/callback?state='.urlencode($state))
            ->assertRedirect()->headers->get('Location');

        $this->assertStringEndsWith('/register?error=no-account', $location);
        $this->assertFalse(User::where('email', 'aina@example.com')->exists());
    }

    public function test_an_expired_signup_state_cannot_create(): void
    {
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn($this->socialiteUser());

        $state = Crypt::encryptString(json_encode(['signup' => true, 'at' => now()->subMinutes(20)->timestamp]));

        $this->get('/api/auth/google/callback?state='.urlencode($state))->assertRedirect();

        $this->assertFalse(User::where('email', 'aina@example.com')->exists());
    }

    public function test_redirect_packs_the_signup_intent_into_state(): void
    {
        $this->configureViaDb();
        $captured = null;
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('with')->once()->with(Mockery::on(function ($params) use (&$captured) {
                $captured = $params['state'] ?? null;

                return true;
            }))->andReturnSelf()
            ->shouldReceive('redirect')->andReturn(new RedirectResponse('https://accounts.google.com/o/oauth2/auth?fake=1'));

        $this->getJson('/api/auth/google/redirect?intent=signup')->assertOk();

        $this->assertNotNull($captured);
        $this->assertTrue(json_decode(Crypt::decryptString($captured), true)['signup']);
    }

    public function test_login_button_still_signs_in_an_existing_google_user(): void
    {
        User::factory()->create(['email' => 'aina@example.com', 'google_id' => 'google-uid-123']);
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn($this->socialiteUser());

        $location = $this->get('/api/auth/google/callback')->assertRedirect()->headers->get('Location');

        $this->assertStringContainsString('/auth/callback?token=', $location);
    }

    public function test_returning_google_user_is_not_flagged_new(): void
    {
        User::factory()->create(['email' => 'aina@example.com', 'google_id' => 'google-uid-123']);
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn($this->socialiteUser());

        $location = $this->get('/api/auth/google/callback')->assertRedirect()->headers->get('Location');

        $this->assertStringNotContainsString('new=1', $location);
    }

    public function test_callback_refuses_to_link_google_to_a_password_account(): void
    {
        // A password-holding account matched only by email must NOT be adopted:
        // it could have been pre-registered by an attacker, and silently linking
        // would hand the real Google owner the attacker's account (takeover).
        $existing = User::factory()->create(['email' => 'aina@example.com']);
        $frontend = rtrim(config('app.frontend_url'), '/');
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn($this->socialiteUser());

        $this->get('/api/auth/google/callback')
            ->assertRedirect("{$frontend}/login?error=email-in-use");

        $existing->refresh();
        $this->assertNull($existing->google_id);
        $this->assertSame(1, User::where('email', 'aina@example.com')->count());
    }

    public function test_linking_google_does_not_verify_an_unverified_account(): void
    {
        $existing = User::factory()->create(['email' => 'aina@example.com', 'password' => null, 'email_verified_at' => null]);
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn($this->socialiteUser());

        $this->get('/api/auth/google/callback')->assertRedirect();

        $this->assertNull($existing->fresh()->email_verified_at);
    }

    public function test_callback_links_google_to_a_passwordless_account(): void
    {
        // No password means nobody set up password access to this account, so
        // adopting it for Google sign-in is safe.
        $existing = User::factory()->create(['email' => 'aina@example.com', 'password' => null]);
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn($this->socialiteUser());

        $this->get('/api/auth/google/callback')->assertRedirect();

        $existing->refresh();
        $this->assertSame('google-uid-123', $existing->google_id);
        $this->assertSame(1, User::where('email', 'aina@example.com')->count());
    }

    public function test_callback_when_unavailable_bounces_to_login_with_error(): void
    {
        $frontend = rtrim(config('app.frontend_url'), '/');

        $this->get('/api/auth/google/callback')
            ->assertRedirect("{$frontend}/login?error=google-unavailable");

        $this->assertSame(0, User::count());
    }
}
