<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\User;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * C1 - SES identities are account-wide, so a domain one tenant has verified
 * reports "verified" for everyone. Only the first legitimate verifier may hold
 * the verified/sending-enabled slot; a second tenant must not be able to ride
 * the real owner's DKIM to send spoofed mail.
 */
class DomainVerifyOwnershipTest extends TestCase
{
    use RefreshDatabase;

    public array $sesCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sesCalls = [];
        $this->app->instance(SesClient::class, $this->fakeSes());
    }

    /** SES fake: identities look verified account-wide (as real SES does). */
    protected function fakeSes(): SesClient
    {
        $test = $this;

        return new class($test) extends SesClient
        {
            public function __construct(protected $test) {}

            public function createDomainIdentity(string $domain): array
            {
                $this->test->sesCalls[] = ['create', $domain];

                return ['tokens' => ['t1', 't2', 't3'], 'status' => 'PENDING'];
            }

            public function getIdentity(string $domain): array
            {
                return [
                    'verified' => true,
                    'dkim_status' => 'SUCCESS',
                    'tokens' => ['t1', 't2', 't3'],
                    'mail_from_domain' => "send.{$domain}",
                    'mail_from_status' => 'SUCCESS',
                ];
            }

            public function setMailFromDomain(string $domain, string $mailFromDomain): void
            {
                $this->test->sesCalls[] = ['mail_from', $domain, $mailFromDomain];
            }

            public function deleteEmailIdentity(string $domain): void
            {
                $this->test->sesCalls[] = ['delete', $domain];
            }
        };
    }

    /** A user that already holds a verified, sending-enabled row for $domain. */
    protected function verifiedOwner(string $domain): User
    {
        $owner = User::factory()->create();
        Domain::create([
            'user_id' => $owner->id,
            'domain' => $domain,
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ]);

        return $owner;
    }

    public function test_second_tenant_cannot_verify_a_domain_already_verified_by_another(): void
    {
        $this->verifiedOwner('shared.com');

        // Attacker adds the same domain (allowed - a harmless pending row) then
        // tries to verify it by riding the account-wide SES status.
        $attacker = User::factory()->create();
        $attackerDomain = Domain::create([
            'user_id' => $attacker->id,
            'domain' => 'shared.com',
            'verification_status' => 'pending',
            'dkim_status' => 'pending',
            'sending_enabled' => false,
        ]);

        Sanctum::actingAs($attacker);
        $this->postJson("/api/domains/{$attackerDomain->id}/verify")
            ->assertStatus(409)
            ->assertJson(['error' => 'domain_claimed']);

        $attackerDomain->refresh();
        $this->assertSame('pending', $attackerDomain->verification_status);
        $this->assertFalse((bool) $attackerDomain->sending_enabled);
    }

    public function test_first_verifier_can_still_verify(): void
    {
        $user = User::factory()->create();
        $domain = Domain::create([
            'user_id' => $user->id,
            'domain' => 'mine.com',
            'verification_status' => 'pending',
            'dkim_status' => 'pending',
            'sending_enabled' => false,
        ]);

        Sanctum::actingAs($user);
        $this->postJson("/api/domains/{$domain->id}/verify")->assertOk();

        $domain->refresh();
        $this->assertSame('verified', $domain->verification_status);
        $this->assertTrue((bool) $domain->sending_enabled);
    }

    public function test_deleting_a_shared_domain_does_not_remove_the_ses_identity(): void
    {
        $this->verifiedOwner('shared.com');

        $attacker = User::factory()->create();
        $attackerDomain = Domain::create([
            'user_id' => $attacker->id,
            'domain' => 'shared.com',
            'verification_status' => 'pending',
            'sending_enabled' => false,
        ]);

        // Attacker deletes their pending row; the SES identity is still
        // referenced by the owner, so it must NOT be deleted account-wide.
        Sanctum::actingAs($attacker);
        $this->deleteJson("/api/domains/{$attackerDomain->id}")->assertOk();

        $this->assertNotContains(['delete', 'shared.com'], $this->sesCalls);
    }
}
