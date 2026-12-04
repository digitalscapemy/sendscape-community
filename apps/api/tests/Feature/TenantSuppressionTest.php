<?php

namespace Tests\Feature;

use App\Models\SendLog;
use App\Models\Suppression;
use App\Models\User;
use App\Services\SesClient;
use App\Services\TenantProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Per-tenant SES suppression lists: a bounce lands on the OWNER's tenant
 * list once the tenant runs one, on the shared account list otherwise, and
 * every removal path targets the same list the entry went to.
 */
class TenantSuppressionTest extends TestCase
{
    use RefreshDatabase;

    protected string $topic = 'arn:aws:sns:ap-southeast-1:123456789012:sendscape-ses-events';

    /** @var array<int, array{0: string, 1: string, 2: ?string}> [address, reason, tenant] */
    public array $suppressed = [];

    /** @var array<int, array{0: string, 1: ?string}> [address, tenant] */
    public array $released = [];

    /** @var array<int, array{0: string, 1: string, 2: array<int, string>}> [tenant, scope, reasons] */
    public array $scoped = [];

    /** Tenants whose scope call must throw. */
    public array $refuseScope = [];

    /** Canned GetTenant answers per tenant name (suppression_scope + reasons). */
    public array $tenants = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.sns.verify_signature' => false,
            'services.sns.topic_arn' => $this->topic,
            'services.ses.account_id' => '123456789012',
            'services.ses.configuration_set' => null,
        ]);
        $test = $this;
        $this->app->instance(SesClient::class, new class($test) extends SesClient
        {
            public function __construct(protected $test) {}

            public function ensureTenant(string $tenantName): bool
            {
                return true;
            }

            public function putTenantSuppressionAttributes(string $tenantName, string $scope = 'TENANT', array $reasons = ['BOUNCE', 'COMPLAINT']): bool
            {
                if (in_array($tenantName, $this->test->refuseScope, true)) {
                    throw new \RuntimeException('AccessDenied: ses:PutTenantSuppressionAttributes');
                }
                $this->test->scoped[] = [$tenantName, $scope, $reasons];

                return true;
            }

            public function suppress(string $address, string $reason, ?string $tenantName = null): bool
            {
                $this->test->suppressed[] = [$address, $reason, $tenantName];

                return true;
            }

            public function unsuppress(string $address, ?string $tenantName = null): bool
            {
                $this->test->released[] = [$address, $tenantName];

                return true;
            }

            public function getTenant(string $tenantName): ?array
            {
                return $this->test->tenants[$tenantName] ?? null;
            }

            public function listTenantResources(string $tenantName): array
            {
                return [];
            }

            public function listTenants(): array
            {
                return [];
            }
        });
    }

    protected function scopedUser(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['ses_tenant_at' => now(), 'ses_suppression_scope' => 'TENANT'])->save();

        return $user;
    }

    protected function sentLog(User $user, string $messageId, string $to = 'bad@gmail.com'): SendLog
    {
        return $user->sendLogs()->create(['ses_message_id' => $messageId, 'from_address' => 'hi@example.com', 'to_address' => $to, 'status' => 'accepted']);
    }

    protected function bounce(string $messageId, string $address, string $subType = 'General'): void
    {
        $this->postJson('/api/webhooks/sns', [
            'Type' => 'Notification',
            'TopicArn' => $this->topic,
            'Message' => json_encode([
                'notificationType' => 'Bounce',
                'mail' => ['messageId' => $messageId],
                'bounce' => ['bounceType' => 'Permanent', 'bounceSubType' => $subType, 'bouncedRecipients' => [['emailAddress' => $address, 'diagnosticCode' => 'smtp; 550 5.1.1 user unknown']]],
            ]),
        ])->assertOk();
    }

    public function test_the_provisioner_scopes_the_tenant_list_once_and_never_blocks_the_tenant(): void
    {
        $user = User::factory()->create();

        $this->assertTrue(app(TenantProvisioner::class)->ensure($user));
        $this->assertSame([["user-{$user->id}", 'TENANT', ['BOUNCE', 'COMPLAINT']]], $this->scoped);
        $this->assertSame('TENANT', $user->fresh()->ses_suppression_scope);
        $this->assertSame("user-{$user->id}", $user->fresh()->sesSuppressionTenant());

        $this->assertTrue(app(TenantProvisioner::class)->ensure($user->fresh()));
        $this->assertCount(1, $this->scoped, 'stamped: not asked again');

        $refused = User::factory()->create();
        $this->refuseScope = ["user-{$refused->id}"];
        $this->assertTrue(app(TenantProvisioner::class)->ensure($refused), 'a refused scope never blocks the tenant');
        $this->assertNotNull($refused->fresh()->ses_tenant_at);
        $this->assertNull($refused->fresh()->ses_suppression_scope);
        $this->assertNull($refused->fresh()->sesSuppressionTenant());
    }

    public function test_bounces_land_on_the_owners_list_or_the_shared_one(): void
    {
        $scoped = $this->scopedUser();
        $shared = User::factory()->create();
        $this->sentLog($scoped, 'msg-scoped');
        $this->sentLog($shared, 'msg-shared', 'other@gmail.com');

        $this->bounce('msg-scoped', 'bad@gmail.com');
        $this->bounce('msg-shared', 'other@gmail.com');
        $this->bounce('msg-unknown', 'stranger@gmail.com'); // unattributed -> platform-wide row

        $this->assertSame([
            ['bad@gmail.com', 'bounce', "user-{$scoped->id}"],
            ['other@gmail.com', 'bounce', null],
            ['stranger@gmail.com', 'bounce', null],
        ], $this->suppressed);
        $this->assertDatabaseHas('suppressions', ['user_id' => $scoped->id, 'address' => 'bad@gmail.com']);
        $this->assertDatabaseHas('suppressions', ['user_id' => null, 'address' => 'stranger@gmail.com']);
    }

    public function test_a_bounce_from_an_address_already_on_a_ses_list_writes_the_row_but_skips_ses(): void
    {
        $user = $this->scopedUser();
        $this->sentLog($user, 'msg-1');

        $this->bounce('msg-1', 'bad@gmail.com', 'OnTenantSuppressionList');
        $this->sentLog($user, 'msg-2', 'two@gmail.com');
        $this->bounce('msg-2', 'two@gmail.com', 'OnAccountSuppressionList');

        $this->assertSame([], $this->suppressed);
        $this->assertSame(2, Suppression::where('user_id', $user->id)->count());
        $this->assertSame(0, SendLog::hardBounced()->count(), 'neither counts toward reputation');
    }

    public function test_every_removal_path_targets_the_list_the_entry_went_to(): void
    {
        $scoped = $this->scopedUser();
        $shared = User::factory()->create();
        $row = $scoped->suppressions()->create(['address' => 'gone@gmail.com', 'reason' => 'bounce', 'detail' => 'smtp; 550 5.1.1']);
        $sharedRow = $shared->suppressions()->create(['address' => 'soft@gmail.com', 'reason' => 'bounce', 'detail' => 'smtp; 452 4.2.2 over quota']);
        $scopedSoft = $scoped->suppressions()->create(['address' => 'full@gmail.com', 'reason' => 'bounce', 'detail' => 'smtp; 452 4.2.2 over quota']);

        Sanctum::actingAs($scoped);
        $this->deleteJson("/api/suppressions/{$row->id}")->assertOk();
        $this->assertSame([['gone@gmail.com', "user-{$scoped->id}"]], $this->released);

        $this->released = [];
        $this->artisan('suppressions:release-soft', ['--apply' => true, '--pace' => 0])->assertExitCode(0);
        $this->assertEqualsCanonicalizing([
            ['soft@gmail.com', null],
            ['full@gmail.com', "user-{$scoped->id}"],
        ], $this->released);
        $this->assertNull($sharedRow->fresh());
        $this->assertNull($scopedSoft->fresh());

        $this->released = [];
        $this->artisan('ses:unsuppress', ['addresses' => ['x@gmail.com'], '--pace' => 0])->assertExitCode(0);
        $this->artisan('ses:unsuppress', ['addresses' => ['y@gmail.com'], '--user' => $scoped->id, '--pace' => 0])
            ->expectsOutputToContain("Tenant list: user-{$scoped->id}")
            ->assertExitCode(0);
        $this->artisan('ses:unsuppress', ['addresses' => ['z@gmail.com'], '--user' => $shared->id, '--pace' => 0])->assertExitCode(1);
        $this->assertSame([['x@gmail.com', null], ['y@gmail.com', "user-{$scoped->id}"]], $this->released);
    }

    public function test_the_command_scopes_every_stamped_tenant_and_migrates_their_rows(): void
    {
        $a = User::factory()->create();
        $a->forceFill(['ses_tenant_at' => now()])->save();
        $b = User::factory()->create();
        $b->forceFill(['ses_tenant_at' => now()])->save();
        $c = User::factory()->create(); // no tenant: never touched
        $a->suppressions()->create(['address' => 'one@gmail.com', 'reason' => 'bounce', 'detail' => 'x']);
        $a->suppressions()->create(['address' => 'two@gmail.com', 'reason' => 'complaint', 'detail' => 'abuse']);
        $a->suppressions()->create(['address' => 'hand@gmail.com', 'reason' => 'manual', 'detail' => null]);
        Suppression::create(['user_id' => null, 'address' => 'global@gmail.com', 'reason' => 'bounce', 'detail' => 'x']);

        $this->artisan('ses:tenants:suppression', ['--dry-run' => true, '--migrate' => true])
            ->expectsOutputToContain('Tenants to update: 2 of 2')
            ->expectsOutputToContain('Rows to migrate (bounce/complaint, per user): 2')
            ->expectsOutputToContain("would scope user-{$a->id} -> TENANT")
            ->assertExitCode(0);
        $this->assertSame([], $this->scoped);
        $this->assertSame([], $this->suppressed);

        $this->artisan('ses:tenants:suppression', ['--pace' => 0])
            ->expectsOutputToContain('2 tenant(s) scoped, 0 failed')
            ->assertExitCode(0);
        $this->assertEqualsCanonicalizing([["user-{$a->id}", 'TENANT', ['BOUNCE', 'COMPLAINT']], ["user-{$b->id}", 'TENANT', ['BOUNCE', 'COMPLAINT']]], $this->scoped);
        $this->assertSame('TENANT', $a->fresh()->ses_suppression_scope);
        $this->assertNull($c->fresh()->ses_suppression_scope);
        $this->assertSame([], $this->suppressed, 'no --migrate: entries untouched');

        // Idempotent, then the migration: tenant list first, account list second, manual + platform-wide rows ignored.
        $this->scoped = [];
        $this->artisan('ses:tenants:suppression', ['--pace' => 0, '--migrate' => true])
            ->expectsOutputToContain("user-{$a->id}: copied 2, released 2 from the account list, failed 0")
            ->assertExitCode(0);
        $this->assertSame([], $this->scoped, 'already stamped');
        $this->assertSame([['one@gmail.com', 'bounce', "user-{$a->id}"], ['two@gmail.com', 'complaint', "user-{$a->id}"]], $this->suppressed);
        $this->assertSame([['one@gmail.com', null], ['two@gmail.com', null]], $this->released);
        $this->assertSame(4, Suppression::count(), 'local rows are never deleted by the migration');

        // Rollback, one user only.
        $this->artisan('ses:tenants:suppression', ['--pace' => 0, '--scope' => 'ACCOUNT', '--user' => $a->id])->assertExitCode(0);
        $this->assertSame([["user-{$a->id}", 'ACCOUNT', ['BOUNCE', 'COMPLAINT']]], $this->scoped);
        $this->assertNull($a->fresh()->ses_suppression_scope);
        $this->assertSame('TENANT', $b->fresh()->ses_suppression_scope);

        $this->refuseScope = ["user-{$a->id}"];
        $this->artisan('ses:tenants:suppression', ['--pace' => 0])->expectsOutputToContain("! user-{$a->id}")->assertExitCode(1);
        $this->artisan('ses:tenants:suppression', ['--scope' => 'ACCOUNT', '--migrate' => true])->assertExitCode(1);
    }

    public function test_the_audit_and_the_superadmin_detail_show_the_suppression_scope(): void
    {
        $own = $this->scopedUser();
        $shared = User::factory()->create();
        $shared->forceFill(['ses_tenant_at' => now()])->save();
        $this->tenants = [
            "user-{$own->id}" => ['sending_status' => 'ENABLED', 'suppression_scope' => 'TENANT', 'suppressed_reasons' => ['BOUNCE', 'COMPLAINT']],
            "user-{$shared->id}" => ['sending_status' => 'ENABLED', 'suppression_scope' => null, 'suppressed_reasons' => []],
        ];

        $this->artisan('ses:tenants:audit', ['--pace' => 0])
            ->expectsOutputToContain("tenant=user-{$own->id} identities=- sets=- domains=0/0 tenant-sends=no suppression=TENANT [BOUNCE, COMPLAINT] · stamp TENANT")
            ->expectsOutputToContain("tenant=user-{$shared->id} identities=- sets=- domains=0/0 tenant-sends=no suppression=ACCOUNT · stamp -")
            ->assertExitCode(0);

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->getJson("/api/superadmin/users/{$own->id}")->assertOk()->assertJsonPath('data.ses_tenant.suppression_scope', 'TENANT');
        $this->getJson("/api/superadmin/users/{$shared->id}")->assertOk()->assertJsonPath('data.ses_tenant.suppression_scope', null);
    }
}
