<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\User;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DomainLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(SesClient::class, $this->fakeSes());
    }

    protected function fakeSes(): SesClient
    {
        return new class extends SesClient
        {
            public function __construct() {}

            public function createDomainIdentity(string $domain): array
            {
                return ['tokens' => ['tok1', 'tok2', 'tok3'], 'status' => 'PENDING'];
            }

            public function setMailFromDomain(string $domain, string $mailFromDomain): void {}

            public function deleteEmailIdentity(string $domain): void {}
        };
    }

    protected function makeDomain(User $user, string $name): Domain
    {
        return Domain::create([
            'user_id' => $user->id,
            'domain' => $name,
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
        ]);
    }

    public function test_free_user_is_capped_at_one_domain(): void
    {
        // Pinned to 1 so the cap mechanics do not depend on the catalog value.
        $user = User::factory()->create();
        $user->forceFill(['domain_limit' => 1])->save();
        Sanctum::actingAs($user);

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'first.my'])->assertStatus(201);

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'second.my'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'domain_limit_reached');

        $this->assertSame(1, $user->domains()->count());
    }

    public function test_superadmin_override_raises_the_cap(): void
    {
        $user = User::factory()->create();
        $this->makeDomain($user, 'first.my');

        $admin = User::factory()->superadmin()->create();
        Sanctum::actingAs($admin);
        $this->patchJson("/api/superadmin/users/{$user->id}", ['domain_limit' => 3])
            ->assertOk()
            ->assertJsonPath('data.domain_limit', 3);

        Sanctum::actingAs($user->fresh());
        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'second.my'])->assertStatus(201);
    }

    public function test_restore_of_a_deleted_domain_is_also_gated(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['domain_limit' => 1])->save();
        Sanctum::actingAs($user);

        // Add and delete one, then fill the single free slot with another.
        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'old.my'])->assertStatus(201);
        $old = $user->domains()->first();
        $this->deleteJson("/api/domains/{$old->id}")->assertOk();
        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'new.my'])->assertStatus(201);

        // Re-adding the deleted one would restore it - over the cap, rejected.
        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'old.my'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'domain_limit_reached');
    }

    public function test_downgrade_keeps_existing_domains_but_blocks_new_adds(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['plan' => 'starter', 'domain_limit' => 10])->save();
        $this->makeDomain($user, 'a.my');
        $this->makeDomain($user, 'b.my');
        $this->makeDomain($user, 'c.my');

        // Simulate the post-grace downgrade.
        $user->forceFill(['plan' => 'free', 'domain_limit' => 1])->save();

        Sanctum::actingAs($user->fresh());
        $this->assertSame(3, $user->domains()->count());
        $this->getJson('/api/domains')->assertOk()->assertJsonCount(3, 'data');

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'd.my'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'domain_limit_reached');
    }
}
