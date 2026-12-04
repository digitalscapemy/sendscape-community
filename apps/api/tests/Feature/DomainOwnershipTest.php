<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\User;
use App\Services\DnsLookup;
use App\Services\SesClient;
use App\Support\DomainOwnership;
use Aws\Command;
use Aws\Exception\AwsException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Two accounts add the same domain. The shared SES identity turns verified
 * for both the moment the real owner publishes DKIM, so the verified slot
 * must go to the account that proves it owns the DNS (its own TXT token) -
 * never to whichever row happens to be checked first.
 */
class DomainOwnershipTest extends TestCase
{
    use RefreshDatabase;

    /** domain => ['verified' => bool, 'tokens' => [...]] - what SES holds. */
    public array $identities = [];

    /** host => TXT values published in DNS. */
    public array $txt = [];

    protected function setUp(): void
    {
        parent::setUp();

        $test = $this;

        $this->app->instance(SesClient::class, new class($test) extends SesClient
        {
            public function __construct(protected $test) {}

            public function forRegion(?string $region): static
            {
                return $this;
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

            public function setMailFromDomain(string $domain, string $mailFromDomain): void {}

            public function setNotificationTopics(string $domain): bool
            {
                return true;
            }

            public function associateIdentityWithTenant(string $tenantName, string $domain): bool
            {
                return true;
            }
        });

        $this->app->instance(DnsLookup::class, new class($test) extends DnsLookup
        {
            public function __construct(protected $test) {}

            public function txt(string $host): array
            {
                return $this->test->txt[$host] ?? [];
            }
        });
    }

    protected function pendingRow(User $user, string $domain): Domain
    {
        $this->identities[$domain] ??= ['verified' => false, 'tokens' => ['k1', 'k2', 'k3']];

        return Domain::create([
            'user_id' => $user->id, 'domain' => $domain,
            'dkim_tokens' => ['k1', 'k2', 'k3'], 'verification_status' => 'pending',
        ]);
    }

    public function test_a_squatter_who_added_first_does_not_win_when_the_owner_publishes_dkim(): void
    {
        $squatter = $this->pendingRow(User::factory()->create(), 'brand.my');
        $owner = $this->pendingRow(User::factory()->create(), 'brand.my');

        // The owner publishes DKIM: SES says verified - for both rows.
        $this->identities['brand.my']['verified'] = true;
        $this->artisan('domains:poll')->assertSuccessful();

        $this->assertSame('pending', $squatter->fresh()->verification_status);
        $this->assertSame('pending', $owner->fresh()->verification_status);

        // Only the owner can publish their own token.
        $this->txt['_sendscape.brand.my'] = [DomainOwnership::record($owner->fresh())['value']];
        $this->artisan('domains:poll')->assertSuccessful();

        $this->assertSame('verified', $owner->fresh()->verification_status);
        $this->assertTrue($owner->fresh()->sending_enabled);
        $this->assertSame('pending', $squatter->fresh()->verification_status);
        $this->assertFalse($squatter->fresh()->sending_enabled);
    }

    public function test_the_dashboard_check_needs_the_token_too_and_shows_the_record(): void
    {
        $squatterUser = User::factory()->create();
        $squatter = $this->pendingRow($squatterUser, 'brand.my');
        $owner = $this->pendingRow(User::factory()->create(), 'brand.my');
        $this->identities['brand.my']['verified'] = true;

        Sanctum::actingAs($squatterUser);
        $this->postJson("/api/domains/{$squatter->id}/verify")
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'pending')
            ->assertJsonPath('data.ownership.required', true)
            ->assertJsonPath('data.ownership.record.name', '_sendscape.brand.my');

        // Someone else's token does not count.
        $this->txt['_sendscape.brand.my'] = [DomainOwnership::record($owner->fresh())['value']];
        $this->postJson("/api/domains/{$squatter->id}/verify")
            ->assertJsonPath('data.verification_status', 'pending');
    }

    public function test_an_uncontested_domain_verifies_on_dkim_alone(): void
    {
        $user = User::factory()->create();
        $row = $this->pendingRow($user, 'solo.my');
        $this->identities['solo.my']['verified'] = true;

        Sanctum::actingAs($user);
        $this->postJson("/api/domains/{$row->id}/verify")
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'verified')
            ->assertJsonPath('data.ownership.required', false);
    }

    public function test_a_verified_owner_is_never_re_gated_by_a_later_squatter(): void
    {
        $this->identities['brand.my'] = ['verified' => true, 'tokens' => ['k1', 'k2', 'k3']];
        $owner = Domain::create([
            'user_id' => User::factory()->create()->id, 'domain' => 'brand.my', 'dkim_tokens' => ['k1', 'k2', 'k3'],
            'verification_status' => 'verified', 'sending_enabled' => true, 'verified_at' => now(),
            'mail_from_status' => 'pending',
        ]);
        $this->pendingRow(User::factory()->create(), 'brand.my');

        $this->artisan('domains:poll')->assertSuccessful();

        $this->assertSame('verified', $owner->fresh()->verification_status);
        $this->assertTrue($owner->fresh()->sending_enabled);
    }

    public function test_every_new_domain_gets_its_own_token(): void
    {
        $a = $this->pendingRow(User::factory()->create(), 'brand.my');
        $b = $this->pendingRow(User::factory()->create(), 'brand.my');

        $this->assertNotEmpty($a->ownership_token);
        $this->assertNotSame($a->ownership_token, $b->ownership_token);
    }
}
