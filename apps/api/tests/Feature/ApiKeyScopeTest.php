<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Domain;
use App\Models\SendLog;
use App\Models\User;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApiKeyScopeTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Domain $example;

    protected Domain $other;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();
        $this->app->instance(SesClient::class, new class extends SesClient
        {
            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                return 'fake-message-id';
            }
        });

        $this->user = User::factory()->create();
        $this->example = $this->verified($this->user, 'example.com');
        $this->other = $this->verified($this->user, 'other.com');
    }

    protected function verified(User $user, string $domain): Domain
    {
        return Domain::create([
            'user_id' => $user->id, 'domain' => $domain, 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
    }

    protected function mint(array $body)
    {
        Sanctum::actingAs($this->user);
        $response = $this->postJson('/api/api-keys', $body + ['name' => 'k']);
        $this->app['auth']->forgetGuards();

        return $response;
    }

    protected function send(string $key, string $from = 'hi@example.com')
    {
        $this->flushHeaders();

        return $this->withToken($key)->postJson('/v1/emails', ['from' => $from, 'to' => ['dest@example.com'], 'subject' => 'Hi', 'text' => 'x']);
    }

    public function test_the_default_is_full_access_and_the_legacy_mint_signature_still_works(): void
    {
        $this->mint([])->assertCreated()
            ->assertJsonPath('data.permission', 'full_access')
            ->assertJsonPath('data.domain', null);

        [$key] = ApiKey::mint($this->user, 'legacy');
        $this->assertSame('full_access', $key->fresh()->permission);
        $this->assertNull($key->expires_at);

        [$expiring] = ApiKey::mint($this->user, 'expiring', ApiKey::PERMISSION_FULL, null, 30);
        $this->assertTrue($expiring->fresh()->expires_at->isFuture());
    }

    public function test_permission_and_domain_are_validated(): void
    {
        $this->mint(['permission' => 'bogus'])->assertStatus(422)->assertJsonValidationErrors(['permission']);

        $foreign = $this->verified(User::factory()->create(), 'foreign.com');
        $this->mint(['domain_id' => $foreign->id])->assertStatus(422)->assertJsonValidationErrors(['domain_id']);

        $this->other->delete();
        $this->mint(['domain_id' => $this->other->id])->assertStatus(422)->assertJsonValidationErrors(['domain_id']);

        $this->mint(['permission' => 'sending_access', 'domain_id' => $this->example->id, 'expires_in_days' => 30])
            ->assertCreated()
            ->assertJsonPath('data.permission', 'sending_access')
            ->assertJsonPath('data.domain', 'example.com');
    }

    public function test_a_sending_only_key_can_send_but_not_read(): void
    {
        $key = $this->mint(['permission' => 'sending_access'])->json('plaintext');

        $id = $this->send($key)->assertStatus(202)->json('id');

        $this->flushHeaders();
        $this->withToken($key)->getJson('/v1/emails')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->flushHeaders();
        $this->withToken($key)->getJson("/v1/emails/{$id}")->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');

        $full = $this->mint([])->json('plaintext');
        $this->flushHeaders();
        $this->withToken($full)->getJson("/v1/emails/{$id}")->assertOk();
    }

    public function test_a_domain_bound_key_only_sends_from_that_domain(): void
    {
        $key = $this->mint(['domain_id' => $this->example->id])->json('plaintext');

        $this->send($key, 'hi@example.com')->assertStatus(202);
        $this->send($key, 'news@updates.example.com')->assertStatus(202); // subdomain resolves to the parent identity
        $this->send($key, 'hi@other.com')->assertStatus(403)->assertJsonPath('error', 'key_domain_mismatch');
        $this->assertSame(2, SendLog::count(), 'a mismatch is a credential error, not a message refusal - no log row');

        // Unverified From: SendCore's verdict, logged like any other.
        $this->send($key, 'hi@unverified.example')->assertStatus(422)->assertJsonPath('error', 'domain_not_verified');
        $this->assertSame(3, SendLog::count());
    }

    public function test_deleting_the_bound_domain_makes_the_key_dead_never_wider(): void
    {
        $key = $this->mint(['domain_id' => $this->example->id])->json('plaintext');
        $this->example->delete();

        $this->send($key, 'hi@example.com')->assertStatus(422)->assertJsonPath('error', 'domain_not_verified');
        $this->send($key, 'hi@other.com')->assertStatus(403)->assertJsonPath('error', 'key_domain_mismatch');

        Sanctum::actingAs($this->user);
        $this->getJson('/api/api-keys')->assertOk()->assertJsonPath('data.0.domain', 'example.com');
    }

    public function test_a_display_name_cannot_smuggle_the_bound_domain_past_the_check(): void
    {
        // The key check and the send must read the SAME address: a first
        // "<...>" match once saw example.com here while SES sent from other.com.
        $key = $this->mint(['domain_id' => $this->example->id])->json('plaintext');

        $this->send($key, '"<hi@example.com>" <hi@other.com>')
            ->assertStatus(403)->assertJsonPath('error', 'key_domain_mismatch');
        $this->assertSame(0, SendLog::count());
    }

    public function test_a_domain_bound_key_cannot_manage_automations(): void
    {
        // An automation carries its own From, so creating one would be a way
        // to send from the account's other domains.
        $key = $this->mint(['domain_id' => $this->example->id])->json('plaintext');
        $this->flushHeaders();

        $this->withToken($key)->getJson('/v1/automations')
            ->assertStatus(403)->assertJsonPath('error', 'key_domain_bound');
        $this->withToken($key)->postJson('/v1/automations', ['name' => 'x'])
            ->assertStatus(403)->assertJsonPath('error', 'key_domain_bound');

        $unbound = $this->mint([])->json('plaintext');
        $this->flushHeaders();
        $this->withToken($unbound)->getJson('/v1/automations')->assertOk();
    }

    public function test_a_domain_bound_key_cannot_send_events(): void
    {
        // An event starts automations, which send from their own From - any
        // of the account's domains - and create contacts.
        $key = $this->mint(['domain_id' => $this->example->id])->json('plaintext');
        $this->flushHeaders();

        $this->withToken($key)->postJson('/v1/events/send', ['event' => 'user.created', 'email' => 'a@dest.com'])
            ->assertStatus(403)->assertJsonPath('error', 'key_domain_bound');
        $this->assertSame(0, $this->user->contacts()->count());

        // Unbound keys keep working, sending-only ones included.
        foreach ([[], ['permission' => 'sending_access']] as $body) {
            $unbound = $this->mint($body)->json('plaintext');
            $this->flushHeaders();
            $this->withToken($unbound)->postJson('/v1/events/send', ['event' => 'user.created', 'email' => 'a@dest.com'])
                ->assertStatus(202);
        }
    }

    public function test_a_domain_bound_key_cannot_change_the_custom_limit(): void
    {
        $this->user->forceFill(['custom_monthly_limit' => 100])->save();
        $key = $this->mint(['domain_id' => $this->example->id])->json('plaintext');

        $this->flushHeaders();
        $this->withToken($key)->putJson('/v1/account/limit/custom', ['limit' => null])
            ->assertStatus(403)->assertJsonPath('error', 'key_domain_bound');
        $this->flushHeaders();
        $this->withToken($key)->putJson('/v1/account/limit/custom', ['limit' => 50])
            ->assertStatus(403)->assertJsonPath('error', 'key_domain_bound');
        $this->flushHeaders();
        $this->withToken($key)->putJson('/v1/account/limit/custom/enable')
            ->assertStatus(403)->assertJsonPath('error', 'key_domain_bound');
        $this->flushHeaders();
        $this->withToken($key)->getJson('/v1/account/limit/custom')->assertOk()->assertJsonPath('limit', 100);

        $this->assertSame(100, (int) $this->user->fresh()->custom_monthly_limit);
    }

    public function test_an_api_key_can_only_tighten_the_custom_limit(): void
    {
        // The cap guards against a leaked key, so a key may add or lower it
        // but never raise, clear or bypass it.
        $key = $this->mint([])->json('plaintext');
        $put = function (string $path, array $body = []) use ($key) {
            $this->flushHeaders();

            return $this->withToken($key)->putJson($path, $body);
        };

        $put('/v1/account/limit/custom', ['limit' => 100])->assertOk()->assertJsonPath('limit', 100);
        $put('/v1/account/limit/custom', ['limit' => 50])->assertOk()->assertJsonPath('limit', 50);
        $put('/v1/account/limit/custom', ['limit' => 50])->assertOk();

        $put('/v1/account/limit/custom', ['limit' => 51])->assertStatus(403)->assertJsonPath('error', 'custom_limit_dashboard_only');
        $put('/v1/account/limit/custom', ['limit' => null])->assertStatus(403)->assertJsonPath('error', 'custom_limit_dashboard_only');
        $put('/v1/account/limit/custom/enable')->assertStatus(403)->assertJsonPath('error', 'custom_limit_dashboard_only');

        $fresh = $this->user->fresh();
        $this->assertSame(50, (int) $fresh->custom_monthly_limit);
        $this->assertNull($fresh->custom_limit_reenabled_key);
    }

    public function test_a_domain_bound_key_reads_only_its_own_domains_sent_mail(): void
    {
        $full = $this->mint([])->json('plaintext');
        $mine = $this->send($full, 'hi@example.com')->assertStatus(202)->json('id');
        $theirs = $this->send($full, 'hi@other.com')->assertStatus(202)->json('id');

        $key = $this->mint(['domain_id' => $this->example->id])->json('plaintext');

        $this->flushHeaders();
        $ids = collect($this->withToken($key)->getJson('/v1/emails')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$mine], $ids);

        $this->flushHeaders();
        $this->withToken($key)->getJson("/v1/emails/{$mine}")->assertOk();
        $this->flushHeaders();
        $this->withToken($key)->getJson("/v1/emails/{$theirs}")->assertNotFound();

        // The unbound key still sees both.
        $this->flushHeaders();
        $this->assertCount(2, $this->withToken($full)->getJson('/v1/emails')->assertOk()->json('data'));
    }
}
