<?php

namespace Tests\Feature;

use App\Exceptions\SendRejected;
use App\Models\Domain;
use App\Models\User;
use App\Services\SendCore;
use App\Services\SesClient;
use Aws\Command;
use Aws\Exception\AwsException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * SES tenants: per-customer reputation isolation. Each user gets a tenant
 * (user-{id}), identities are associated to it, and sends carry TenantName -
 * but ONLY when both the tenant and the association are confirmed in SES
 * (stamped timestamps), so a half-configured tenant can never break sending.
 * When AWS pauses a tenant for reputation (SendingPausedException and the
 * tenant reads DISABLED), the user is auto-paused - AWS's verdict feeds our
 * kill switch. The same error for a paused ACCOUNT must never touch the user.
 */
class SesTenantTest extends TestCase
{
    use RefreshDatabase;

    public array $tenantCalls = [];

    public bool $failTenantCalls = false;

    /** Simulates local dev with no AWS_ACCOUNT_ID configured. */
    public bool $tenantSkipped = false;

    /** The TenantName received by the last fake send. */
    public ?string $sentTenant = 'UNSET';

    public bool $sendThrowsPaused = false;

    /** What the fake reports for GetAccount / GetTenant. Null = lookup failed. */
    public ?string $enforcementStatus = 'HEALTHY';

    public ?string $tenantStatus = 'DISABLED';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenantCalls = [];
        $this->sentTenant = 'UNSET';
        $this->app->instance(SesClient::class, $this->fakeSes());
    }

    protected function fakeSes(): SesClient
    {
        $test = $this;

        return new class($test) extends SesClient
        {
            public function __construct(protected $test) {}

            public function createDomainIdentity(string $domain): array
            {
                return ['tokens' => ['t1', 't2', 't3'], 'status' => 'PENDING'];
            }

            public function setMailFromDomain(string $domain, string $mailFromDomain): void {}

            public function setNotificationTopics(string $domain): bool
            {
                return true;
            }

            public function ensureTenant(string $tenantName): bool
            {
                if ($this->test->failTenantCalls) {
                    throw new \RuntimeException('AccessDenied: ses:CreateTenant');
                }
                if ($this->test->tenantSkipped) {
                    return false;
                }
                $this->test->tenantCalls[] = ['tenant', $tenantName];

                return true;
            }

            public function associateIdentityWithTenant(string $tenantName, string $domain): bool
            {
                if ($this->test->failTenantCalls) {
                    throw new \RuntimeException('AccessDenied: ses:CreateTenantResourceAssociation');
                }
                if ($this->test->tenantSkipped) {
                    return false;
                }
                $this->test->tenantCalls[] = ['associate', $tenantName, $domain];

                return true;
            }

            public function dissociateIdentityFromTenant(string $tenantName, string $domain): void
            {
                $this->test->tenantCalls[] = ['dissociate', $tenantName, $domain];
            }

            public function getIdentity(string $domain): array
            {
                return [
                    'verified' => true,
                    'dkim_status' => 'SUCCESS',
                    'tokens' => ['t1', 't2', 't3'],
                    'mail_from_domain' => 'send.'.$domain,
                    'mail_from_status' => 'SUCCESS',
                ];
            }

            public function accountEnforcementStatus(): ?string
            {
                return $this->test->enforcementStatus;
            }

            public function getTenantSendingStatus(string $tenantName): ?string
            {
                return $this->test->tenantStatus;
            }

            public function deleteEmailIdentity(string $domain): void {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                if ($this->test->sendThrowsPaused) {
                    throw new AwsException(
                        'Sending is paused for tenant',
                        new Command('SendEmail'),
                        ['code' => 'SendingPausedException'],
                    );
                }
                $this->test->sentTenant = $tenantName;

                return 'fake-message-id';
            }
        };
    }

    protected function verifiedDomain(User $user, array $attrs = []): Domain
    {
        return Domain::create(array_merge([
            'user_id' => $user->id,
            'domain' => 'example.com',
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ], $attrs));
    }

    protected function payload(): array
    {
        return [
            'from' => 'hello@example.com',
            'to' => ['user@dest.com'],
            'subject' => 'Hi',
            'html' => '<p>Hi</p>',
        ];
    }

    public function test_store_creates_tenant_and_association_and_stamps_both(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'kites.my'])->assertCreated();

        $this->assertContains(['tenant', "user-{$user->id}"], $this->tenantCalls);
        $this->assertContains(['associate', "user-{$user->id}", 'kites.my'], $this->tenantCalls);
        $this->assertNotNull($user->fresh()->ses_tenant_at);
        $this->assertNotNull(Domain::where('domain', 'kites.my')->first()->ses_tenant_at);
    }

    public function test_store_survives_a_tenant_failure(): void
    {
        $this->failTenantCalls = true;
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'kites.my'])->assertCreated();

        $this->assertNull($user->fresh()->ses_tenant_at);
        $this->assertNull(Domain::where('domain', 'kites.my')->first()->ses_tenant_at);
    }

    public function test_store_does_not_stamp_when_account_id_is_not_configured(): void
    {
        $this->tenantSkipped = true;
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'kites.my'])->assertCreated();

        $this->assertNull($user->fresh()->ses_tenant_at);
        $this->assertNull(Domain::where('domain', 'kites.my')->first()->ses_tenant_at);
    }

    public function test_verify_heals_missing_tenant_wiring(): void
    {
        $user = User::factory()->create();
        $domain = Domain::create([
            'user_id' => $user->id,
            'domain' => 'kites.my',
            'verification_status' => 'pending',
        ]);

        Sanctum::actingAs($user);
        $this->postJson("/api/domains/{$domain->id}/verify")->assertOk();

        $this->assertContains(['associate', "user-{$user->id}", 'kites.my'], $this->tenantCalls);
        $this->assertNotNull($user->fresh()->ses_tenant_at);
        $this->assertNotNull($domain->fresh()->ses_tenant_at);
    }

    public function test_verify_does_not_recall_ses_when_stamped(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['ses_tenant_at' => now()])->save();
        $domain = Domain::create([
            'user_id' => $user->id,
            'domain' => 'kites.my',
            'verification_status' => 'pending',
            'ses_tenant_at' => now(),
        ]);

        Sanctum::actingAs($user);
        $this->postJson("/api/domains/{$domain->id}/verify")->assertOk();

        $this->assertSame([], $this->tenantCalls);
    }

    public function test_send_carries_the_tenant_when_fully_configured(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['ses_tenant_at' => now()])->save();
        $this->verifiedDomain($user, ['ses_tenant_at' => now()]);

        $core = new SendCore($this->app->make(SesClient::class));
        $log = $core->send($user->fresh(), $this->payload());

        $this->assertSame('accepted', $log->status);
        $this->assertSame("user-{$user->id}", $this->sentTenant);
    }

    public function test_send_omits_the_tenant_when_not_fully_configured(): void
    {
        // Domain associated but tenant stamp missing (or vice versa) - the
        // send must NOT carry TenantName or SES would reject it.
        $user = User::factory()->create();
        $this->verifiedDomain($user, ['ses_tenant_at' => now()]);

        $core = new SendCore($this->app->make(SesClient::class));
        $log = $core->send($user->fresh(), $this->payload());

        $this->assertSame('accepted', $log->status);
        $this->assertNull($this->sentTenant);
    }

    public function test_aws_tenant_pause_auto_pauses_the_user(): void
    {
        $this->sendThrowsPaused = true;
        $user = User::factory()->create();
        $user->forceFill(['ses_tenant_at' => now()])->save();
        $this->verifiedDomain($user, ['ses_tenant_at' => now()]);
        $user = $user->fresh();

        $core = new SendCore($this->app->make(SesClient::class));

        try {
            $core->send($user, $this->payload());
            $this->fail('expected SendRejected');
        } catch (SendRejected $e) {
            $this->assertSame('tenant_paused', $e->reason);
            $this->assertSame(403, $e->status);
        }

        $this->assertTrue($user->fresh()->is_paused, 'AWS pausing the tenant must trip our kill switch');
        $rejected = $user->sendLogs()->sole();
        $this->assertSame('rejected', $rejected->status);
        $this->assertStringStartsWith('tenant_paused:', $rejected->error);
    }

    /** @return array<string, array{0: ?string, 1: ?string, 2: bool}> enforcement, tenant status, carries a tenant */
    public static function notTheCustomersPause(): array
    {
        return [
            'account shut down, tenant also disabled' => ['SHUTDOWN', 'DISABLED', true],
            'account shut down, tenant enabled' => ['SHUTDOWN', 'ENABLED', true],
            'account healthy, tenant enabled' => ['HEALTHY', 'ENABLED', true],
            'tenant status lookup failed' => ['HEALTHY', null, true],
            'both lookups failed' => [null, null, true],
            'send carried no tenant' => ['SHUTDOWN', null, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notTheCustomersPause')]
    public function test_a_pause_not_proven_to_be_the_tenants_leaves_the_customer_alone(?string $enforcement, ?string $tenant, bool $carriesTenant): void
    {
        $this->sendThrowsPaused = true;
        $this->enforcementStatus = $enforcement;
        $this->tenantStatus = $tenant;
        $user = User::factory()->create();
        $user->forceFill(['ses_tenant_at' => $carriesTenant ? now() : null])->save();
        $this->verifiedDomain($user, ['ses_tenant_at' => $carriesTenant ? now() : null]);
        $user = $user->fresh();

        $core = new SendCore($this->app->make(SesClient::class));

        try {
            $core->send($user, $this->payload());
            $this->fail('expected SendRejected');
        } catch (SendRejected $e) {
            $this->assertSame('sending_unavailable', $e->reason);
            $this->assertSame(503, $e->status);
        }

        $fresh = $user->fresh();
        $this->assertFalse((bool) $fresh->is_paused, 'An account-level pause must not pause the customer');
        $this->assertNull($fresh->paused_reason);
        $log = $user->sendLogs()->sole();
        $this->assertSame('failed', $log->status);
        $this->assertSame(SendCore::SENDING_UNAVAILABLE_LOG, $log->error);
    }

    public function test_destroy_dissociates_the_identity_from_the_tenant(): void
    {
        $user = User::factory()->create();
        $domain = $this->verifiedDomain($user, ['ses_tenant_at' => now()]);

        Sanctum::actingAs($user);
        $this->deleteJson("/api/domains/{$domain->id}")->assertOk();

        $this->assertContains(['dissociate', "user-{$user->id}", 'example.com'], $this->tenantCalls);
    }

    /**
     * SES can hold an association we never stamped (news.acme-events.com, 2026-09),
     * and an identity with one cannot be deleted - so the dissociation must
     * not depend on our own ses_tenant_at.
     */
    public function test_destroy_dissociates_even_without_our_tenant_stamp(): void
    {
        $user = User::factory()->create();
        $domain = $this->verifiedDomain($user, ['ses_tenant_at' => null]);

        Sanctum::actingAs($user);
        $this->deleteJson("/api/domains/{$domain->id}")->assertOk();

        $this->assertContains(['dissociate', "user-{$user->id}", 'example.com'], $this->tenantCalls);
    }

    public function test_sync_command_backfills_users_and_domains(): void
    {
        $user = User::factory()->create();
        $this->verifiedDomain($user);
        $this->verifiedDomain($user, ['domain' => 'second.my']);
        $done = User::factory()->create();
        $done->forceFill(['ses_tenant_at' => now()])->save();
        $this->verifiedDomain($done, ['domain' => 'done.my', 'ses_tenant_at' => now()]);

        $this->artisan('ses:sync-tenants')->assertSuccessful();

        $this->assertNotNull($user->fresh()->ses_tenant_at);
        $this->assertNotNull(Domain::where('domain', 'example.com')->first()->ses_tenant_at);
        $this->assertNotNull(Domain::where('domain', 'second.my')->first()->ses_tenant_at);
        // The already-stamped domain was not re-associated.
        $this->assertNotContains(['associate', "user-{$done->id}", 'done.my'], $this->tenantCalls);
    }
}
