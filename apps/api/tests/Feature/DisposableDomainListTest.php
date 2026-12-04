<?php

namespace Tests\Feature;

use App\Models\User;
use App\Rules\NotDisposableEmail;
use App\Services\DomainBlocklist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Our own disposable list plus the community list (bundled, refreshed daily
 * into the cache by `disposable:update`).
 */
class DisposableDomainListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        NotDisposableEmail::flush();
    }

    protected function tearDown(): void
    {
        NotDisposableEmail::flush();
        parent::tearDown();
    }

    /** A valid-looking community list: big, with mailinator, and the extra domain. */
    private function communityList(string $extra = 'fresh-throwaway.test'): string
    {
        $lines = ['# comment', 'mailinator.com', $extra];

        for ($i = 0; $i < 1200; $i++) {
            $lines[] = "throwaway{$i}.example-disposable.net";
        }

        return implode("\n", $lines)."\n";
    }

    public function test_the_bundled_community_list_is_applied(): void
    {
        // In the community file, not in our own list.
        $this->assertTrue(NotDisposableEmail::isDisposable('yopmail.com'));
        $this->assertTrue(NotDisposableEmail::isDisposable('guerrillamail.com'));
        $this->assertGreaterThan(5000, count(NotDisposableEmail::domains()));

        $this->postJson('/api/auth/register', ['accept_terms' => true,
            'name' => 'Ali Bakar',
            'email' => 'ali@yopmail.com',
            'password' => 'password1234',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_the_bundled_list_names_no_mainstream_provider(): void
    {
        $community = (string) file_get_contents(resource_path(NotDisposableEmail::COMMUNITY_PATH));

        $this->assertTrue(NotDisposableEmail::looksValid($community));

        foreach (['gmail.com', 'outlook.com', 'outlook.fr', 'yahoo.com', 'icloud.com', 'example.com'] as $domain) {
            $this->assertFalse(NotDisposableEmail::isDisposable($domain), $domain);
        }
    }

    public function test_the_update_command_caches_a_valid_list(): void
    {
        Http::fake(['raw.githubusercontent.com/*' => Http::response($this->communityList())]);

        $this->artisan('disposable:update')->assertSuccessful();

        $this->assertNotNull(Cache::get(NotDisposableEmail::CACHE_KEY));
        $this->assertTrue(NotDisposableEmail::isDisposable('fresh-throwaway.test'));
        // Our own list still applies on top of the downloaded one.
        $this->assertTrue(NotDisposableEmail::isDisposable('10mail.org'));
    }

    public function test_a_list_naming_gmail_is_never_stored(): void
    {
        Http::fake(['raw.githubusercontent.com/*' => Http::response($this->communityList('gmail.com'))]);

        $this->artisan('disposable:update')->assertFailed();

        $this->assertNull(Cache::get(NotDisposableEmail::CACHE_KEY));
        $this->assertFalse(NotDisposableEmail::isDisposable('gmail.com'));
    }

    public function test_a_tiny_or_failed_download_keeps_the_current_list(): void
    {
        Http::fake(['raw.githubusercontent.com/*' => Http::sequence()
            ->push("mailinator.com\n")
            ->push('', 500)]);

        $this->artisan('disposable:update')->assertFailed();
        $this->artisan('disposable:update')->assertFailed();

        $this->assertNull(Cache::get(NotDisposableEmail::CACHE_KEY));
        $this->assertTrue(NotDisposableEmail::isDisposable('yopmail.com'));
    }

    public function test_a_corrupt_cached_copy_falls_back_to_the_bundled_one(): void
    {
        Cache::forever(NotDisposableEmail::CACHE_KEY, 'not a list');

        $this->assertTrue(NotDisposableEmail::isDisposable('yopmail.com'));
    }

    /*
    | Superadmin panel
    */

    public function test_the_panel_needs_a_superadmin(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/superadmin/disposable-domains')->assertForbidden();
    }

    public function test_the_panel_reports_the_list(): void
    {
        $this->actingAs(User::factory()->superadmin()->create())
            ->getJson('/api/superadmin/disposable-domains')
            ->assertOk()
            ->assertJsonPath('data.source', 'bundled')
            ->assertJsonPath('data.updated_at', null)
            ->assertJsonPath('data.allowed', []);
    }

    public function test_update_now_refreshes_and_reports_the_date(): void
    {
        Http::fake(['raw.githubusercontent.com/*' => Http::response($this->communityList())]);

        $this->actingAs(User::factory()->superadmin()->create())
            ->postJson('/api/superadmin/disposable-domains/refresh')
            ->assertOk()
            ->assertJsonPath('data.source', 'downloaded')
            ->assertJsonPath('data.community', 1202);

        $this->assertNotNull(Cache::get(NotDisposableEmail::UPDATED_KEY));
    }

    public function test_a_failed_update_answers_502_and_keeps_the_list(): void
    {
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 500)]);

        $this->actingAs(User::factory()->superadmin()->create())
            ->postJson('/api/superadmin/disposable-domains/refresh')
            ->assertStatus(502)
            ->assertJsonPath('error', 'update_failed');

        $this->assertTrue(NotDisposableEmail::isDisposable('yopmail.com'));
    }

    public function test_check_explains_why_a_domain_is_blocked(): void
    {
        $admin = User::factory()->superadmin()->create();
        app(DomainBlocklist::class)->block('spam-co.test', DomainBlocklist::KIND_EMAIL, 'spam');

        $this->actingAs($admin)->getJson('/api/superadmin/disposable-domains/check?domain=ali@10minutemail.be')
            ->assertOk()
            ->assertJsonPath('data.domain', '10minutemail.be')
            ->assertJsonPath('data.disposable', 'community')
            ->assertJsonPath('data.blocked', true);

        $this->actingAs($admin)->getJson('/api/superadmin/disposable-domains/check?domain=yopmail.com')
            ->assertJsonPath('data.disposable', 'own');

        $this->actingAs($admin)->getJson('/api/superadmin/disposable-domains/check?domain=mail.spam-co.test')
            ->assertJsonPath('data.banned.domain', 'spam-co.test')
            ->assertJsonPath('data.disposable', null)
            ->assertJsonPath('data.blocked', true);

        $this->actingAs($admin)->getJson('/api/superadmin/disposable-domains/check?domain=gmail.com')
            ->assertJsonPath('data.blocked', false);
    }

    public function test_an_allowed_domain_can_sign_up_until_the_exception_is_removed(): void
    {
        $admin = User::factory()->superadmin()->create();

        $this->actingAs($admin)->postJson('/api/superadmin/disposable-domains/allow', ['domain' => 'yopmail.com', 'reason' => 'real customer'])
            ->assertOk()
            ->assertJsonPath('data.allowed.0.domain', 'yopmail.com')
            ->assertJsonPath('data.allowed.0.reason', 'real customer');

        $this->assertFalse(NotDisposableEmail::isDisposable('yopmail.com'));
        $this->assertFalse(NotDisposableEmail::isDisposable('team.yopmail.com'));

        // The exception survives a refresh.
        Http::fake(['raw.githubusercontent.com/*' => Http::response($this->communityList('yopmail.com'))]);
        $this->artisan('disposable:update')->assertSuccessful();
        $this->assertFalse(NotDisposableEmail::isDisposable('yopmail.com'));

        $this->actingAs($admin)->deleteJson('/api/superadmin/disposable-domains/allow/yopmail.com')
            ->assertOk()
            ->assertJsonPath('data.allowed', []);

        $this->assertTrue(NotDisposableEmail::isDisposable('yopmail.com'));
    }

    public function test_allow_refuses_a_non_domain(): void
    {
        $this->actingAs(User::factory()->superadmin()->create())
            ->postJson('/api/superadmin/disposable-domains/allow', ['domain' => 'com'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('domain');
    }

    public function test_the_email_domains_table_lists_bans_then_throwaway_providers(): void
    {
        $admin = User::factory()->superadmin()->create();
        $this->actingAs($admin)->postJson('/api/superadmin/blocked-domains', ['domain' => 'spam-co.test', 'kind' => 'email'])->assertCreated();
        User::factory()->create(['email' => 'old@yopmail.com']);

        $all = $this->actingAs($admin)->getJson('/api/superadmin/blocked-domains?kind=email&per_page=25')->assertOk();
        $this->assertSame('ban', $all->json('data.0.type'));
        $this->assertSame('throwaway', $all->json('data.1.type'));
        $this->assertSame(1, $all->json('counts.ban'));
        $this->assertSame(count(NotDisposableEmail::domains()), $all->json('counts.throwaway'));
        $this->assertSame(1 + count(NotDisposableEmail::domains()), $all->json('total'));

        // Page 2 continues the throwaway list where page 1 stopped.
        $page2 = $this->actingAs($admin)->getJson('/api/superadmin/blocked-domains?kind=email&per_page=25&page=2')->assertOk();
        $this->assertSame('throwaway', $page2->json('data.0.type'));
        $this->assertNotSame($all->json('data.24.domain'), $page2->json('data.0.domain'));

        $yop = $this->actingAs($admin)->getJson('/api/superadmin/blocked-domains?kind=email&source=throwaway&search=yopmail.com')->assertOk();
        $row = collect($yop->json('data'))->firstWhere('domain', 'yopmail.com');
        $this->assertContains($row['source'], ['own', 'community']);
        $this->assertSame(1, $row['matching_users']);
        $this->assertFalse($row['allowed']);
        $this->assertSame(0, $yop->json('counts.ban'));

        $this->actingAs($admin)->postJson('/api/superadmin/disposable-domains/allow', ['domain' => 'yopmail.com'])->assertOk();
        $row = collect($this->actingAs($admin)->getJson('/api/superadmin/blocked-domains?kind=email&source=throwaway&search=yopmail.com')->json('data'))->firstWhere('domain', 'yopmail.com');
        $this->assertTrue($row['allowed']);

        $bans = $this->actingAs($admin)->getJson('/api/superadmin/blocked-domains?kind=email&source=ban')->assertOk();
        $this->assertSame(1, $bans->json('total'));
    }
}
