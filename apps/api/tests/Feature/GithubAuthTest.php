<?php

namespace Tests\Feature;

use App\Mail\VerifyEmailMail;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Mail;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GithubProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

/**
 * GitHub sign-in. The flow is shared with Google (SocialAuthController), so
 * this pins the GitHub wiring plus the one GitHub-specific case: an account
 * with no primary verified email.
 */
class GithubAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.github.client_id' => null,
            'services.github.client_secret' => null,
            'services.github.redirect' => null,
            'services.google.client_id' => null,
            'services.google.client_secret' => null,
        ]);
    }

    protected function configureViaDb(bool $enabled = true): void
    {
        Setting::set('github.client_id', 'Iv1.db-client-id');
        Setting::set('github.client_secret', 'db-secret');
        Setting::set('github.enabled', $enabled ? '1' : '0');
    }

    protected function mockProvider(): Mockery\MockInterface
    {
        $provider = Mockery::mock(GithubProvider::class);
        Socialite::shouldReceive('buildProvider')->andReturn($provider);

        return $provider;
    }

    protected function socialiteUser(array $attributes = []): SocialiteUser
    {
        return (new SocialiteUser)->map($attributes + [
            // GitHub ids are integers on the wire.
            'id' => 583231,
            'name' => null,
            'nickname' => 'aina-dev',
            'email' => 'aina@example.com',
            'avatar' => 'https://avatars.githubusercontent.com/u/583231',
        ]);
    }

    protected function frontend(): string
    {
        return rtrim(config('app.frontend_url'), '/');
    }

    public function test_config_reports_github_independently_of_google(): void
    {
        $this->getJson('/api/auth/config')
            ->assertOk()
            ->assertExactJson(['google' => false, 'github' => false, 'signups' => true, 'automation_ai' => false, 'turnstile_site_key' => null]);

        $this->configureViaDb();

        $this->getJson('/api/auth/config')
            ->assertOk()
            ->assertExactJson(['google' => false, 'github' => true, 'signups' => true, 'automation_ai' => false, 'turnstile_site_key' => null]);
    }

    public function test_env_credentials_enable_github_until_the_db_toggle_says_otherwise(): void
    {
        config(['services.github.client_id' => 'env-id', 'services.github.client_secret' => 'env-secret']);
        $this->getJson('/api/auth/config')->assertJsonPath('github', true);

        Setting::set('github.enabled', '0');
        $this->getJson('/api/auth/config')->assertJsonPath('github', false);
    }

    public function test_redirect_is_404_when_unavailable(): void
    {
        $this->getJson('/api/auth/github/redirect')->assertStatus(404);
    }

    public function test_redirect_returns_consent_url_when_available(): void
    {
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('with')->andReturnSelf()
            ->shouldReceive('redirect')->andReturn(new RedirectResponse('https://github.com/login/oauth/authorize?fake=1'));

        $this->getJson('/api/auth/github/redirect?nonce='.self::SOCIAL_NONCE)
            ->assertOk()
            ->assertJson(['url' => 'https://github.com/login/oauth/authorize?fake=1']);
    }

    public function test_callback_creates_a_new_user_named_after_the_login_when_name_is_blank(): void
    {
        Mail::fake();
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn($this->socialiteUser());

        $location = $this->get('/api/auth/github/callback'.$this->signupState())->assertRedirect()->headers->get('Location');

        $user = User::where('email', 'aina@example.com')->firstOrFail();
        $this->assertSame('583231', $user->github_id);
        $this->assertNull($user->google_id);
        $this->assertSame('aina-dev', $user->name);
        $this->assertNull($user->password);
        $this->assertNull($user->email_verified_at);
        Mail::assertQueued(VerifyEmailMail::class, 1);
        $this->assertStringStartsWith("{$this->frontend()}/auth/callback?code=", $location);
        $this->exchangeSocialCode($location)->assertOk()->assertJsonPath('new', true)->assertJsonStructure(['token']);
    }

    public function test_returning_user_matches_on_github_id_even_after_an_email_change(): void
    {
        $existing = User::factory()->create(['email' => 'old@example.com', 'github_id' => '583231']);
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn($this->socialiteUser(['email' => 'new@example.com']));

        $location = $this->get('/api/auth/github/callback'.$this->loginState())->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith("{$this->frontend()}/auth/callback?code=", $location);
        $this->assertSame(1, User::count());
        $this->assertSame('old@example.com', $existing->fresh()->email);
    }

    public function test_no_verified_email_refuses_a_new_account(): void
    {
        // Socialite returns null when the GitHub account has no primary,
        // verified address - there is nothing safe to create an account on.
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn($this->socialiteUser(['email' => null]));

        $this->get('/api/auth/github/callback'.$this->loginState())
            ->assertRedirect("{$this->frontend()}/login?error=email-missing");

        $this->assertSame(0, User::count());
    }

    public function test_no_verified_email_still_lets_a_linked_account_sign_in(): void
    {
        User::factory()->create(['email' => 'aina@example.com', 'github_id' => '583231']);
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn($this->socialiteUser(['email' => null]));

        $location = $this->get('/api/auth/github/callback'.$this->loginState())->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith("{$this->frontend()}/auth/callback?code=", $location);
    }

    public function test_refuses_to_link_github_to_a_password_account(): void
    {
        $existing = User::factory()->create(['email' => 'aina@example.com']);
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn($this->socialiteUser());

        $this->get('/api/auth/github/callback'.$this->loginState())
            ->assertRedirect("{$this->frontend()}/login?error=email-in-use");

        $this->assertNull($existing->fresh()->github_id);
    }

    public function test_links_github_to_a_passwordless_google_account(): void
    {
        // Both providers proved the address and nobody set a password, so the
        // same person may sign in either way.
        $existing = User::factory()->create([
            'email' => 'aina@example.com',
            'password' => null,
            'google_id' => 'google-uid-123',
        ]);
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn($this->socialiteUser());

        $this->get('/api/auth/github/callback'.$this->loginState())->assertRedirect();

        $existing->refresh();
        $this->assertSame('583231', $existing->github_id);
        $this->assertSame('google-uid-123', $existing->google_id);
        $this->assertSame(1, User::count());
    }

    public function test_suspended_account_signs_in_to_limited_mode(): void
    {
        $user = User::factory()->create(['github_id' => '583231']);
        $user->forceFill(['suspended_at' => now()])->save();
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn($this->socialiteUser());

        // Same as the password form: a session, which the API then limits to
        // health + appeals (EnsureNotSuspended everywhere else).
        $location = $this->get('/api/auth/github/callback'.$this->loginState())->assertRedirect()->headers->get('Location');
        $this->assertStringNotContainsString('account-suspended', $location);
    }

    public function test_callback_when_unavailable_bounces_to_login_with_error(): void
    {
        $this->get('/api/auth/github/callback')
            ->assertRedirect("{$this->frontend()}/login?error=github-unavailable");

        $this->assertSame(0, User::count());
    }

    public function test_superadmin_can_configure_github_and_the_secret_stays_write_only(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_superadmin' => true])->save();
        $this->actingAs($admin, 'sanctum');

        $this->patchJson('/api/superadmin/integrations/github', ['enabled' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors('enabled');

        $this->patchJson('/api/superadmin/integrations/github', [
            'client_id' => 'Iv1.abc',
            'client_secret' => 'gh-secret',
            'enabled' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.github.enabled', true)
            ->assertJsonPath('data.github.configured', true)
            ->assertJsonPath('data.github.has_secret', true)
            ->assertJsonPath('data.github.redirect_uri', rtrim(config('app.url'), '/').'/api/auth/github/callback')
            ->assertJsonMissing(['client_secret' => 'gh-secret']);

        $this->assertSame('gh-secret', Setting::get('github.client_secret'));
    }

    public function test_github_signs_in_on_the_primary_verified_email_socialite_resolves(): void
    {
        // Socialite swaps the profile email for /user/emails' primary+verified
        // entry; that is the address the passwordless account is adopted on.
        $existing = User::factory()->create(['email' => 'aina@example.com', 'password' => null]);
        $this->configureViaDb();
        $this->mockProvider()
            ->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn($this->socialiteUser());

        $location = $this->get('/api/auth/github/callback'.$this->loginState())->assertRedirect()->headers->get('Location');

        $this->assertSame('583231', $existing->fresh()->github_id);
        $this->exchangeSocialCode($location)->assertOk()->assertJsonStructure(['token']);
    }
}
