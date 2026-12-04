<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\User;
use App\Services\SesClient;
use Aws\Command;
use Aws\Exception\AwsException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * One domain, one account: the first account to verify a domain owns it.
 * Another account may add it (a harmless pending row) but is refused at
 * verify, must not touch the owner's shared SES identity, and must not
 * inherit the owner's DKIM when the owner removes the domain.
 */
class DomainClaimTest extends TestCase
{
    use RefreshDatabase;

    /** domain => ['verified' => bool, 'tokens' => [...]] - what SES holds. */
    public array $identities = [];

    public array $calls = [];

    public int $generation = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(SesClient::class, $this->fakeSes());
    }

    protected function fakeSes(): SesClient
    {
        $test = $this;

        return new class($test) extends SesClient
        {
            public function __construct(protected $test) {}

            public function forRegion(?string $region): static
            {
                return $this;
            }

            public function createDomainIdentity(string $domain): array
            {
                $this->test->calls[] = ['create', $domain];

                if (! isset($this->test->identities[$domain])) {
                    $g = ++$this->test->generation;
                    $this->test->identities[$domain] = ['verified' => false, 'tokens' => ["g{$g}a", "g{$g}b", "g{$g}c"]];
                }

                return ['tokens' => $this->test->identities[$domain]['tokens'], 'status' => 'PENDING'];
            }

            public function getIdentity(string $domain): array
            {
                $identity = $this->test->identities[$domain] ?? null;

                if (! $identity) {
                    throw new AwsException('not found', new Command('GetEmailIdentity'), ['code' => 'NotFoundException']);
                }

                return [
                    'verified' => $identity['verified'],
                    'dkim_status' => $identity['verified'] ? 'SUCCESS' : 'PENDING',
                    'tokens' => $identity['tokens'],
                    'mail_from_domain' => "send.{$domain}",
                    'mail_from_status' => 'SUCCESS',
                ];
            }

            public function setMailFromDomain(string $domain, string $mailFromDomain): void
            {
                $this->test->calls[] = ['mail_from', $domain];
            }

            public function setNotificationTopics(string $domain): bool
            {
                $this->test->calls[] = ['topics', $domain];

                return true;
            }

            public function associateIdentityWithTenant(string $tenantName, string $domain): bool
            {
                $this->test->calls[] = ['associate', $tenantName, $domain];

                return true;
            }

            public function dissociateIdentityFromTenant(string $tenantName, string $domain): void
            {
                $this->test->calls[] = ['dissociate', $tenantName, $domain];
            }

            public function deleteEmailIdentity(string $domain): void
            {
                $this->test->calls[] = ['delete', $domain];
                unset($this->test->identities[$domain]);
            }
        };
    }

    /** An account holding a verified row whose SES identity is verified. */
    protected function owner(string $domain): array
    {
        $owner = User::factory()->create();
        $this->identities[$domain] = ['verified' => true, 'tokens' => ['own1', 'own2', 'own3']];
        $row = Domain::create([
            'user_id' => $owner->id,
            'domain' => $domain,
            'dkim_tokens' => ['own1', 'own2', 'own3'],
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ]);

        return [$owner, $row];
    }

    public function test_adding_a_domain_verified_elsewhere_is_allowed_but_claimed_and_leaves_the_identity_alone(): void
    {
        $this->owner('taken.my');
        $other = User::factory()->create();

        Sanctum::actingAs($other);
        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'taken.my'])
            ->assertCreated()
            ->assertJsonPath('data.claimed', true)
            ->assertJsonPath('data.verification_status', 'pending')
            ->assertJsonPath('data.sending_enabled', false);

        // No MAIL FROM rewrite, no notification topics, no tenant association
        // on the owner's identity.
        foreach ($this->calls as $call) {
            $this->assertNotContains($call[0], ['mail_from', 'topics', 'associate'], json_encode($this->calls));
        }
    }

    public function test_claimed_row_is_refused_at_verify_even_while_ses_reports_unverified(): void
    {
        $this->owner('taken.my');
        // The owner's DNS is briefly broken: SES no longer says verified.
        $this->identities['taken.my']['verified'] = false;

        $other = User::factory()->create();
        $row = Domain::create(['user_id' => $other->id, 'domain' => 'taken.my', 'verification_status' => 'pending']);

        Sanctum::actingAs($other);
        $this->postJson("/api/domains/{$row->id}/verify")
            ->assertStatus(409)
            ->assertJsonPath('error', 'domain_claimed');

        $this->assertSame([], $this->calls, 'a claimed verify must not touch SES at all');
    }

    public function test_domains_list_flags_claimed_rows_only(): void
    {
        [$owner] = $this->owner('taken.my');
        $other = User::factory()->create();
        Domain::create(['user_id' => $other->id, 'domain' => 'taken.my', 'verification_status' => 'pending']);

        Sanctum::actingAs($other);
        $this->getJson('/api/domains')->assertJsonPath('data.0.claimed', true);

        Sanctum::actingAs($owner);
        $this->getJson('/api/domains')->assertJsonPath('data.0.claimed', false);
    }

    public function test_owner_removal_deletes_the_identity_so_the_claimant_cannot_inherit_it(): void
    {
        [$owner, $ownerRow] = $this->owner('taken.my');
        $other = User::factory()->create();
        $row = Domain::create([
            'user_id' => $other->id,
            'domain' => 'taken.my',
            'dkim_tokens' => ['own1', 'own2', 'own3'],
            'verification_status' => 'pending',
            'ses_tenant_at' => now(),
        ]);

        Sanctum::actingAs($owner);
        $this->deleteJson("/api/domains/{$ownerRow->id}")->assertOk();

        $this->assertContains(['delete', 'taken.my'], $this->calls);
        // The claimant's legacy tenant association is detached first (SES
        // refuses to delete an identity a tenant holds) and its stamp cleared.
        $this->assertContains(['dissociate', $other->sesTenantName(), 'taken.my'], $this->calls);
        $this->assertNull($row->fresh()->ses_tenant_at);

        // The claimant's next check re-creates the identity with FRESH keys
        // and stays pending - the owner's DKIM records prove nothing for them.
        Sanctum::actingAs($other);
        $response = $this->postJson("/api/domains/{$row->id}/verify")
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'pending')
            ->assertJsonPath('data.claimed', false)
            ->assertJsonPath('data.sending_enabled', false);

        $tokens = $row->fresh()->dkim_tokens;
        $this->assertNotEquals(['own1', 'own2', 'own3'], $tokens);
        $this->assertStringContainsString($tokens[0].'._domainkey.taken.my', json_encode($response->json('data.dns_records')));

        // Once they publish the new records, they own it.
        $this->identities['taken.my']['verified'] = true;
        $this->postJson("/api/domains/{$row->id}/verify")
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'verified')
            ->assertJsonPath('data.sending_enabled', true);
    }

    public function test_claimant_removing_their_row_never_touches_the_owner_identity(): void
    {
        $this->owner('taken.my');
        $other = User::factory()->create();
        $row = Domain::create(['user_id' => $other->id, 'domain' => 'taken.my', 'verification_status' => 'pending']);

        Sanctum::actingAs($other);
        $this->deleteJson("/api/domains/{$row->id}")->assertOk();

        $this->assertNotContains(['delete', 'taken.my'], $this->calls);
        $this->assertTrue($this->identities['taken.my']['verified']);
    }

    public function test_a_stranger_cannot_reset_a_pending_owners_dkim_by_adding_and_deleting(): void
    {
        // Real owner mid-setup (not verified yet), stranger adds then deletes.
        $owner = User::factory()->create();
        $this->identities['setup.my'] = ['verified' => false, 'tokens' => ['own1', 'own2', 'own3']];
        Domain::create(['user_id' => $owner->id, 'domain' => 'setup.my', 'dkim_tokens' => ['own1', 'own2', 'own3'], 'verification_status' => 'pending']);

        $stranger = User::factory()->create();
        $row = Domain::create(['user_id' => $stranger->id, 'domain' => 'setup.my', 'verification_status' => 'pending']);

        Sanctum::actingAs($stranger);
        $this->deleteJson("/api/domains/{$row->id}")->assertOk();

        $this->assertNotContains(['delete', 'setup.my'], $this->calls);
        $this->assertSame(['own1', 'own2', 'own3'], $this->identities['setup.my']['tokens']);
    }

    public function test_last_row_removal_still_deletes_the_identity(): void
    {
        $user = User::factory()->create();
        $this->identities['solo.my'] = ['verified' => false, 'tokens' => ['a', 'b', 'c']];
        $row = Domain::create(['user_id' => $user->id, 'domain' => 'solo.my', 'verification_status' => 'pending']);

        Sanctum::actingAs($user);
        $this->deleteJson("/api/domains/{$row->id}")->assertOk();

        $this->assertContains(['delete', 'solo.my'], $this->calls);
    }

    public function test_poll_skips_claimed_rows_and_missing_identities(): void
    {
        $this->owner('taken.my');
        $other = User::factory()->create();
        $claimed = Domain::create(['user_id' => $other->id, 'domain' => 'taken.my', 'verification_status' => 'pending']);
        $orphan = Domain::create(['user_id' => $other->id, 'domain' => 'gone.my', 'verification_status' => 'pending']);

        $this->artisan('domains:poll')->assertSuccessful();

        $this->assertSame('pending', $claimed->fresh()->verification_status);
        $this->assertSame('pending', $orphan->fresh()->verification_status);
        $this->assertNotContains(['mail_from', 'taken.my'], $this->calls);
    }
}
