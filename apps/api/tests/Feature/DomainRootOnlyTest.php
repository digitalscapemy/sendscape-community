<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Services\SesClient;
use App\Support\PublicSuffixList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A subdomain can be added only after its root is verified on the same
 * account. Stops one controller of lovie.me spreading x.lovie.me,
 * y.lovie.me ... across separate accounts, while keeping Resend-style
 * per-subdomain sending domains for legitimate customers.
 */
class DomainRootOnlyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PublicSuffixList::forget();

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

    protected function tearDown(): void
    {
        PublicSuffixList::forget();
        parent::tearDown();
    }

    public function test_customer_can_add_root_domains_including_multi_label_suffixes(): void
    {
        Sanctum::actingAs(User::factory()->create(['domain_limit' => 10]));

        foreach (['kedai.my', 'syarikat.com.my', 'example.co.uk', 'sekolah.edu.my'] as $root) {
            $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => $root])->assertCreated();
        }
    }

    public function test_customer_cannot_add_a_subdomain(): void
    {
        Sanctum::actingAs(User::factory()->create(['domain_limit' => 10]));

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'promo.lovie.me'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'subdomain_not_allowed')
            ->assertJsonPath('message', 'Add and verify lovie.me first. After that you can add promo.lovie.me, or send from it straight away.');

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'mail.syarikat.com.my'])
            ->assertStatus(422)->assertJsonPath('error', 'subdomain_not_allowed');

        // Free subdomain providers (PSL private section) count as subdomains.
        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'spam.duckdns.org'])
            ->assertStatus(422)->assertJsonPath('error', 'subdomain_not_allowed');

        $this->assertDatabaseCount('domains', 0);
    }

    public function test_a_refused_subdomain_alerts_the_operator_and_names_other_accounts(): void
    {
        $spammer = User::factory()->create(['email' => 'first@spam.test']);
        Domain::create(['user_id' => $spammer->id, 'domain' => 'lovie.me', 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now()]);

        $user = User::factory()->create(['email' => 'second@spam.test', 'domain_limit' => 10]);
        Sanctum::actingAs($user);

        Log::spy();

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'x.lovie.me'])->assertStatus(422);
        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'y.lovie.me'])->assertStatus(422);

        // Audit row per attempt, operator-only.
        $this->assertSame(2, SecurityEvent::where('event', 'domain.subdomain_refused')->where('user_id', $user->id)->count());
        $row = SecurityEvent::where('event', 'domain.subdomain_refused')->first();
        $this->assertSame('lovie.me', $row->meta['root']);
        $this->assertSame([$spammer->id], $row->meta['other_accounts']);
        $this->getJson('/api/settings/security-events')->assertOk()->assertJsonCount(0, 'data');

        // One Slack warning per account + root per day, naming the holder.
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($msg) => str_contains($msg, 'root held by another account')
            && str_contains($msg, 'x.lovie.me') && str_contains($msg, 'first@spam.test'));
    }

    public function test_a_pending_root_is_not_enough(): void
    {
        $user = User::factory()->create(['domain_limit' => 10]);
        Sanctum::actingAs($user);

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'lovie.me'])->assertCreated();

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'news.lovie.me'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'subdomain_not_allowed')
            ->assertJsonPath('message', 'Verify lovie.me first, then you can add news.lovie.me.');
    }

    public function test_subdomains_can_be_added_once_the_root_is_verified_on_the_account(): void
    {
        $user = User::factory()->create(['domain_limit' => 10]);
        Sanctum::actingAs($user);

        $id = $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'syarikat.com.my'])->assertCreated()->json('data.id');
        $this->postJson("/api/domains/{$id}/verify")->assertOk();

        // Resend-style: each subdomain is its own sending domain with its own DKIM.
        foreach (['updates.syarikat.com.my', 'a.b.syarikat.com.my'] as $sub) {
            $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => $sub])->assertCreated()->assertJsonPath('data.domain', $sub);
        }

        $this->assertSame(0, SecurityEvent::where('event', 'domain.subdomain_refused')->count());
    }

    public function test_a_bare_suffix_is_not_a_domain(): void
    {
        Sanctum::actingAs(User::factory()->create(['domain_limit' => 10]));

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'com.my'])
            ->assertStatus(422)->assertJsonPath('error', 'invalid_domain');
    }

    public function test_second_account_cannot_take_a_subdomain_of_a_claimed_root(): void
    {
        $owner = User::factory()->create();
        Domain::create(['user_id' => $owner->id, 'domain' => 'lovie.me', 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now()]);

        Sanctum::actingAs(User::factory()->create(['domain_limit' => 10]));

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'x.lovie.me'])
            ->assertStatus(422)->assertJsonPath('error', 'subdomain_not_allowed');

        $id = $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'lovie.me'])->assertCreated()->json('data.id');
        $this->postJson("/api/domains/{$id}/verify")->assertStatus(409)->assertJsonPath('error', 'domain_claimed');
    }

    public function test_existing_subdomain_rows_keep_working(): void
    {
        $user = User::factory()->create(['domain_limit' => 10]);
        $row = Domain::create(['user_id' => $user->id, 'domain' => 'news.acme-events.com',
            'verification_status' => 'pending', 'dkim_status' => 'pending']);
        Sanctum::actingAs($user);

        $this->postJson("/api/domains/{$row->id}/verify")->assertOk();
        $this->assertSame('verified', $row->fresh()->verification_status);
    }

    public function test_operator_can_still_add_a_subdomain_for_a_customer(): void
    {
        $customer = User::factory()->create(['domain_limit' => 10]);
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->postJson("/api/superadmin/users/{$customer->id}/domains", ['domain' => 'mail.bigcorp.com'])
            ->assertCreated();
        $this->assertDatabaseHas('domains', ['user_id' => $customer->id, 'domain' => 'mail.bigcorp.com']);
    }

    public function test_update_command_caches_a_valid_list_and_rejects_garbage(): void
    {
        $dat = file_get_contents(resource_path(PublicSuffixList::BUNDLED_PATH));

        $withNew = str_replace('// ===BEGIN ICANN DOMAINS===', "// ===BEGIN ICANN DOMAINS===\nnewsuffix.example", $dat);
        Http::fake(['publicsuffix.org/*' => Http::sequence()->push('<html>oops</html>')->push($withNew)]);

        $this->artisan('psl:update')->assertFailed();
        $this->assertNull(Cache::get(PublicSuffixList::CACHE_KEY));

        $this->artisan('psl:update')->assertSuccessful();
        $this->assertNotNull(Cache::get(PublicSuffixList::CACHE_KEY));

        // The fresh copy is what domain adds now read.
        $this->assertNull(PublicSuffixList::current()->registrableDomain('newsuffix.example'));
    }
}
