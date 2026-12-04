<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IntegrationsApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Tests control env-layer config explicitly; start with none.
        config([
            'services.google.client_id' => null,
            'services.google.client_secret' => null,
            'services.google.redirect' => null,
            'services.chip.brand_id' => null,
            'services.chip.secret_key' => null,
            'services.chip.webhook_public_key' => null,
        ]);
    }

    protected function admin(): User
    {
        $admin = User::factory()->superadmin()->create();
        Sanctum::actingAs($admin);

        return $admin;
    }

    public function test_guest_gets_401(): void
    {
        $this->getJson('/api/superadmin/integrations')->assertStatus(401);
        $this->patchJson('/api/superadmin/integrations/google', [])->assertStatus(401);
    }

    public function test_regular_user_gets_403(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/superadmin/integrations')->assertStatus(403);
        $this->patchJson('/api/superadmin/integrations/google', [])->assertStatus(403);
    }

    public function test_unknown_integration_gets_404(): void
    {
        $this->admin();

        $this->patchJson('/api/superadmin/integrations/paypal', [])->assertStatus(404);
    }

    public function test_index_shows_unconfigured_state(): void
    {
        $this->admin();

        $this->getJson('/api/superadmin/integrations')
            ->assertOk()
            ->assertJson(['data' => ['google' => [
                'enabled' => false,
                'configured' => false,
                'client_id' => null,
                'has_secret' => false,
                'source' => 'unconfigured',
            ]]])
            ->assertJsonPath('data.google.redirect_uri', url('/api/auth/google/callback'));
    }

    public function test_patch_saves_credentials_without_leaking_the_secret(): void
    {
        $this->admin();
        $secret = 'GOCSPX-super-secret-value';

        $response = $this->patchJson('/api/superadmin/integrations/google', [
            'client_id' => '123-abc.apps.googleusercontent.com',
            'client_secret' => $secret,
            'enabled' => true,
        ])->assertOk()
            ->assertJsonPath('data.google.enabled', true)
            ->assertJsonPath('data.google.configured', true)
            ->assertJsonPath('data.google.has_secret', true)
            ->assertJsonPath('data.google.source', 'database');

        // Write-only: the plaintext secret never appears in any response.
        $this->assertStringNotContainsString($secret, $response->getContent());
        $this->assertStringNotContainsString(
            $secret,
            $this->getJson('/api/superadmin/integrations')->getContent()
        );
    }

    public function test_secret_is_encrypted_at_rest(): void
    {
        $this->admin();
        $secret = 'GOCSPX-encrypt-me';

        $this->patchJson('/api/superadmin/integrations/google', ['client_secret' => $secret])->assertOk();

        $raw = DB::table('settings')->where('key', 'google.client_secret')->value('value');
        $this->assertNotNull($raw);
        $this->assertStringNotContainsString($secret, $raw);
        $this->assertSame($secret, Setting::get('google.client_secret'));
    }

    public function test_patch_without_secret_keeps_the_saved_one(): void
    {
        $this->admin();
        Setting::set('google.client_secret', 'GOCSPX-keep-me');

        $this->patchJson('/api/superadmin/integrations/google', [
            'client_id' => 'new-id.apps.googleusercontent.com',
        ])->assertOk()
            ->assertJsonPath('data.google.has_secret', true);

        $this->assertSame('GOCSPX-keep-me', Setting::get('google.client_secret'));
    }

    public function test_enabling_without_credentials_is_rejected(): void
    {
        $this->admin();

        $this->patchJson('/api/superadmin/integrations/google', ['enabled' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['enabled']);

        $this->assertNull(Setting::get('google.enabled'));
    }

    public function test_enabling_with_env_only_credentials_works(): void
    {
        $this->admin();
        config([
            'services.google.client_id' => 'env-id.apps.googleusercontent.com',
            'services.google.client_secret' => 'env-secret',
        ]);

        $this->patchJson('/api/superadmin/integrations/google', ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.google.enabled', true)
            ->assertJsonPath('data.google.source', 'env');
    }

    public function test_derived_redirect_uri_comes_from_app_url_not_the_request(): void
    {
        $this->admin();
        config(['app.url' => 'https://api.sendscape.test']);

        // Must be deterministic from APP_URL - deriving from the incoming
        // request (url() helper) produced proxy-mangled URIs in production
        // like http://sendscape.ai:443, breaking the Google Console match.
        $this->getJson('/api/superadmin/integrations', ['X-Forwarded-Proto' => 'http'])
            ->assertOk()
            ->assertJsonPath(
                'data.google.redirect_uri',
                'https://api.sendscape.test/api/auth/google/callback'
            );
    }

    public function test_disable_toggle_persists(): void
    {
        $this->admin();
        Setting::set('google.client_id', 'id');
        Setting::set('google.client_secret', 'secret');
        Setting::set('google.enabled', '1');

        $this->patchJson('/api/superadmin/integrations/google', ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.google.enabled', false)
            ->assertJsonPath('data.google.configured', true);
    }
}
