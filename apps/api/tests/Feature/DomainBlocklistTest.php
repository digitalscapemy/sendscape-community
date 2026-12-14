<?php

namespace Tests\Feature;

use App\Models\BlockedDomain;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use App\Services\DomainBlocklist;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

class DomainBlocklistTest extends TestCase
{
    use RefreshDatabase;

    protected function block(string $domain = 'lovie.me', string $kind = DomainBlocklist::KIND_SENDING): BlockedDomain
    {
        return app(DomainBlocklist::class)->block($domain, $kind, 'spam');
    }

    protected function blockEmail(string $domain = 'lovie.me'): BlockedDomain
    {
        return $this->block($domain, DomainBlocklist::KIND_EMAIL);
    }

    protected function fakeSes(): void
    {
        $this->app->instance(SesClient::class, new class extends SesClient
        {
            public function __construct() {}

            public function createDomainIdentity(string $domain): array
            {
                return ['tokens' => ['a', 'b', 'c'], 'status' => 'PENDING'];
            }

            public function setMailFromDomain(string $domain, string $mailFromDomain): void {}

            public function getIdentity(string $domain): array
            {
                return ['verified' => true, 'dkim_status' => 'SUCCESS', 'tokens' => ['a', 'b', 'c'],
                    'mail_from_domain' => 'send.'.$domain, 'mail_from_status' => 'SUCCESS'];
            }
        });
    }

    public function test_normalisation_and_subdomain_matching(): void
    {
        $this->assertSame('lovie.me', DomainBlocklist::normalize(' https://*.LOVIE.me/path '));
        $this->assertSame('lovie.me', DomainBlocklist::normalize('@lovie.me'));
        $this->assertFalse(DomainBlocklist::isValid('me'));

        $this->block();
        $list = app(DomainBlocklist::class);

        $this->assertTrue($list->isBlocked('lovie.me'));
        $this->assertTrue($list->isBlocked('abc.mail.lovie.me'));
        $this->assertFalse($list->isBlocked('notlovie.me'));
        $this->assertFalse($list->isBlocked('lovie.me.example.com'));

        $this->blockEmail();
        $this->assertTrue($list->isBlockedEmail('x@abc.LOVIE.me'));
        $this->assertFalse($list->isBlockedEmail('x@notlovie.me'));
    }

    public function test_email_and_sending_lists_are_independent(): void
    {
        $list = app(DomainBlocklist::class);

        $this->block('sender-only.com');
        $this->assertTrue($list->isBlocked('sender-only.com'));
        $this->assertFalse($list->isBlockedEmail('ali@sender-only.com'));

        $this->blockEmail('ceducom.com');
        $this->assertTrue($list->isBlockedEmail('mikhail@ceducom.com'));
        $this->assertFalse($list->isBlocked('ceducom.com'));

        // A sending block does not stop signups...
        $this->postJson('/api/auth/register', ['accept_terms' => true,
            'name' => 'Ali', 'email' => 'ali@sender-only.com', 'password' => 'password1234',
        ])->assertCreated();

        // ...and an email block does not stop someone adding it as a sending domain.
        $this->fakeSes();
        Sanctum::actingAs(User::factory()->create(['domain_limit' => 5]));
        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'ceducom.com'])->assertCreated();
    }

    public function test_register_refuses_blocked_domain_and_subdomains(): void
    {
        $this->blockEmail();

        foreach (['ali@lovie.me', 'ali@x7.lovie.me'] as $i => $email) {
            $this->postJson('/api/auth/register', ['accept_terms' => true,
                'name' => 'Ali', 'email' => $email, 'password' => 'password1234',
            ])->assertStatus(422)->assertJsonValidationErrors('email');
        }

        $this->assertDatabaseCount('users', 0);
    }

    public function test_google_signup_on_a_blocked_domain_is_refused(): void
    {
        $this->blockEmail();
        Setting::set('google.client_id', 'db-id.apps.googleusercontent.com');
        Setting::set('google.client_secret', 'db-secret');
        Setting::set('google.enabled', '1');

        $provider = Mockery::mock(GoogleProvider::class);
        Socialite::shouldReceive('buildProvider')->andReturn($provider);
        $provider->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn((new SocialiteUser)->map([
                'id' => 'g-1', 'name' => 'Spam', 'nickname' => null, 'email' => 'a@b.lovie.me', 'avatar' => null,
            ])->setRaw(['email_verified' => true]));

        $location = $this->get('/api/auth/google/callback'.$this->signupState())->assertRedirect()->headers->get('Location');

        $this->assertStringEndsWith('/login?error=email-not-accepted', $location);
        $this->assertDatabaseMissing('users', ['google_id' => 'g-1']);
    }

    public function test_customer_cannot_add_or_verify_a_blocked_sending_domain(): void
    {
        $this->fakeSes();
        $user = User::factory()->create(['domain_limit' => 5]);
        Sanctum::actingAs($user);

        // A subdomain row from before customers were limited to root domains.
        $domain = Domain::create(['user_id' => $user->id, 'domain' => 'promo.lovie.me', 'verification_status' => 'pending', 'dkim_status' => 'pending']);

        $this->block();

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'other.lovie.me'])
            ->assertStatus(422)->assertJsonPath('error', 'domain_blocked');
        $this->postJson("/api/domains/{$domain->id}/verify")
            ->assertStatus(422)->assertJsonPath('error', 'domain_blocked');
        $this->assertNull($domain->fresh()->verified_at);
    }

    public function test_the_scheduled_poll_never_verifies_a_blocked_domain(): void
    {
        $this->fakeSes(); // SES reports the identity verified
        $user = User::factory()->create();
        $domain = Domain::create(['user_id' => $user->id, 'domain' => 'x.lovie.me', 'verification_status' => 'pending', 'dkim_status' => 'pending']);
        $this->block();

        $this->artisan('domains:poll')->assertSuccessful();

        $domain->refresh();
        $this->assertSame('pending', $domain->verification_status);
        $this->assertFalse((bool) $domain->sending_enabled);
    }

    public function test_operator_can_block_list_and_unblock(): void
    {
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->postJson('/api/superadmin/blocked-domains', ['domain' => 'me', 'kind' => 'sending'])->assertStatus(422);
        $this->postJson('/api/superadmin/blocked-domains', ['domain' => 'lovie.me'])->assertStatus(422)->assertJsonValidationErrors('kind');

        $id = $this->postJson('/api/superadmin/blocked-domains', ['domain' => '*.Lovie.me', 'kind' => 'sending', 'reason' => 'spam wave'])
            ->assertCreated()
            ->assertJsonPath('data.domain', 'lovie.me')
            ->assertJsonPath('data.kind', 'sending')
            ->json('data.id');

        // Idempotent per kind; the other kind is a separate entry.
        $this->postJson('/api/superadmin/blocked-domains', ['domain' => 'lovie.me', 'kind' => 'sending'])->assertOk();
        $this->postJson('/api/superadmin/blocked-domains', ['domain' => 'lovie.me', 'kind' => 'email'])
            ->assertCreated()->assertJsonPath('data.kind', 'email');

        $this->getJson('/api/superadmin/blocked-domains')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.kind', 'sending');
        $this->getJson('/api/superadmin/blocked-domains?kind=email&source=ban')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.kind', 'email');
        $this->getJson('/api/superadmin/blocked-domains?kind=bogus')->assertStatus(422);

        $this->deleteJson("/api/superadmin/blocked-domains/{$id}")->assertOk();
        $this->assertDatabaseCount('blocked_domains', 1);
    }

    public function test_matches_and_bulk_suspend_catch_existing_accounts(): void
    {
        $operator = User::factory()->superadmin()->create(['email' => 'op@lovie.me']);
        $byEmail = User::factory()->create(['email' => 'a@x1.lovie.me']);
        $byDomain = User::factory()->create(['email' => 'b@gmail.com']);
        Domain::create(['user_id' => $byDomain->id, 'domain' => 'y2.lovie.me', 'verification_status' => 'verified', 'dkim_status' => 'success']);
        $innocent = User::factory()->create(['email' => 'c@notlovie.me']);
        $byDomain->createToken('dash');

        $emailEntry = $this->blockEmail();
        $sendingEntry = $this->block();
        Sanctum::actingAs($operator);

        // Each list only catches what it blocks: addresses vs sending domains.
        $ids = collect($this->getJson("/api/superadmin/blocked-domains/{$emailEntry->id}/matches")->assertOk()->json('data'))->pluck('id');
        $this->assertEqualsCanonicalizing([$operator->id, $byEmail->id], $ids->all());

        $ids = collect($this->getJson("/api/superadmin/blocked-domains/{$sendingEntry->id}/matches")->assertOk()->json('data'))->pluck('id');
        $this->assertEqualsCanonicalizing([$byDomain->id], $ids->all());

        $this->postJson("/api/superadmin/blocked-domains/{$emailEntry->id}/suspend-matches", ['reason' => 'spam wave'])
            ->assertOk()->assertJsonPath('data.suspended', 1);
        $this->assertFalse($byDomain->fresh()->isSuspended());

        $this->postJson("/api/superadmin/blocked-domains/{$sendingEntry->id}/suspend-matches", ['reason' => 'spam wave'])
            ->assertOk()->assertJsonPath('data.suspended', 1);

        $this->assertTrue($byEmail->fresh()->isSuspended());
        $this->assertTrue($byDomain->fresh()->isSuspended());
        $this->assertSame(0, $byDomain->tokens()->count());
        $this->assertFalse($innocent->fresh()->isSuspended());
        $this->assertFalse($operator->fresh()->isSuspended());
    }

    public function test_non_admins_cannot_reach_the_blocklist(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/superadmin/blocked-domains')->assertForbidden();
        $this->postJson('/api/superadmin/blocked-domains', ['domain' => 'lovie.me', 'kind' => 'email'])->assertForbidden();
    }
}
