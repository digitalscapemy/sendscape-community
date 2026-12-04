<?php

namespace Tests\Feature;

use App\Console\Commands\SetupSesConfigSet;
use App\Models\Domain;
use App\Models\User;
use App\Services\SesClient;
use App\Services\TenantProvisioner;
use Aws\Command as AwsCommand;
use Aws\Exception\AwsException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SesConfigSetSetupTest extends TestCase
{
    use RefreshDatabase;

    protected string $topic = 'arn:aws:sns:ap-southeast-1:123456789012:sendscape-ses-events';

    /** @var array<int, array<int, string>> */
    public array $calls = [];

    /** Tenants whose configuration-set association must throw. */
    public array $refuse = [];

    /** Sets that "exist" in SES; ensureConfigurationSet returns unchanged for them. */
    public array $sets = [];

    /** @var array<string, array<int, array{type: string, arn: string}>> canned ListTenantResources per tenant */
    public array $resources = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.ses.account_id' => '123456789012',
            'services.ses.region' => 'ap-southeast-1',
            'services.sns.topic_arn' => $this->topic,
            'services.ses.configuration_set' => null,
        ]);
        $test = $this;
        $this->app->instance(SesClient::class, new class($test) extends SesClient
        {
            public function __construct(protected $test) {}

            public function ensureTenant(string $tenantName): bool
            {
                $this->test->calls[] = ['tenant', $tenantName];

                return true;
            }

            public function ensureConfigurationSet(string $name): string
            {
                $this->test->calls[] = ['set', $name];
                if (in_array($name, $this->test->sets, true)) {
                    return 'unchanged';
                }
                $this->test->sets[] = $name;

                return 'created';
            }

            public function ensureEventDestination(string $name, string $topicArn, array $types = self::EVENT_TYPES): string
            {
                $this->test->calls[] = ['destination', $name, $topicArn, implode(',', $types)];

                return 'created';
            }

            public function associateConfigSetWithTenant(string $tenantName, ?string $name = null): bool
            {
                if (in_array($tenantName, $this->test->refuse, true)) {
                    throw new AwsException('denied', new AwsCommand('CreateTenantResourceAssociation'), ['code' => 'AccessDeniedException']);
                }
                $this->test->calls[] = ['associate-set', $tenantName, (string) $name];

                return true;
            }

            public function associateIdentityWithTenant(string $tenantName, string $domain): bool
            {
                $this->test->calls[] = ['associate-identity', $tenantName, $domain];

                return true;
            }

            public function listTenantResources(string $tenantName): array
            {
                return $this->test->resources[$tenantName] ?? [];
            }

            public function listTenants(): array
            {
                return array_merge(array_keys($this->test->resources), ['user-999']);
            }

            public function createDomainIdentity(string $domain): array
            {
                return ['tokens' => ['t1', 't2', 't3'], 'status' => 'PENDING'];
            }

            public function setMailFromDomain(string $domain, string $mailFromDomain): void {}

            public function setNotificationTopics(string $domain): bool
            {
                return true;
            }
        });
    }

    protected function stampedUser(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['ses_tenant_at' => now()])->save();

        return $user;
    }

    protected function callsOfType(string $type): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c[0] === $type));
    }

    public function test_refuses_without_topic_or_account_id(): void
    {
        config(['services.sns.topic_arn' => null]);
        $this->artisan('ses:setup-config-set')->assertExitCode(1);
        config(['services.sns.topic_arn' => $this->topic, 'services.ses.account_id' => null]);
        $this->artisan('ses:setup-config-set')->assertExitCode(1);
        $this->assertSame([], $this->calls);
    }

    public function test_dry_run_lists_the_plan_and_calls_nothing(): void
    {
        $user = $this->stampedUser();

        $this->artisan('ses:setup-config-set', ['--dry-run' => true])
            ->expectsOutputToContain('Configuration set: '.SetupSesConfigSet::DEFAULT_NAME)
            ->expectsOutputToContain("would associate user-{$user->id}")
            ->assertExitCode(0);

        $this->assertSame([], $this->calls);
        $this->assertNull($user->fresh()->ses_config_set);
    }

    public function test_creates_the_set_and_destination_and_associates_every_stamped_tenant_once(): void
    {
        $a = $this->stampedUser();
        $b = $this->stampedUser();
        $c = User::factory()->create(); // no tenant - never touched

        $this->artisan('ses:setup-config-set', ['--pace' => 0])
            ->expectsOutputToContain('set: created')
            ->expectsOutputToContain('destination: created')
            ->expectsOutputToContain('SES_CONFIGURATION_SET=sendscape-v1')
            ->assertExitCode(0);

        $this->assertSame([['set', 'sendscape-v1']], $this->callsOfType('set'));
        $this->assertSame([['destination', 'sendscape-v1', $this->topic, implode(',', SesClient::EVENT_TYPES)]], $this->callsOfType('destination'));
        $this->assertEqualsCanonicalizing([
            ['associate-set', "user-{$a->id}", 'sendscape-v1'],
            ['associate-set', "user-{$b->id}", 'sendscape-v1'],
        ], $this->callsOfType('associate-set'));
        $this->assertSame('sendscape-v1', $a->fresh()->ses_config_set);
        $this->assertSame('sendscape-v1', $b->fresh()->ses_config_set);
        $this->assertNull($c->fresh()->ses_config_set);

        // Idempotent: the stamps skip every tenant, the set is unchanged.
        $this->calls = [];
        $this->artisan('ses:setup-config-set', ['--pace' => 0])->expectsOutputToContain('set: unchanged')->assertExitCode(0);
        $this->assertSame([], $this->callsOfType('associate-set'));

        // --force re-associates (SES swallows AlreadyExists); a different --name is a new stamp.
        $this->artisan('ses:setup-config-set', ['--pace' => 0, '--force' => true])->assertExitCode(0);
        $this->assertCount(2, $this->callsOfType('associate-set'));
        $this->artisan('ses:setup-config-set', ['--pace' => 0, '--name' => 'sendscape-v2'])->assertExitCode(0);
        $this->assertSame('sendscape-v2', $a->fresh()->ses_config_set);
    }

    public function test_a_refused_tenant_is_reported_and_the_rest_still_get_stamped(): void
    {
        $ok = $this->stampedUser();
        $bad = $this->stampedUser();
        $this->refuse = ["user-{$bad->id}"];

        $this->artisan('ses:setup-config-set', ['--pace' => 0])
            ->expectsOutputToContain("! user-{$bad->id}")
            ->expectsOutputToContain('Associated 1 tenant(s), 1 failed')
            ->assertExitCode(1);

        $this->assertSame('sendscape-v1', $ok->fresh()->ses_config_set);
        $this->assertNull($bad->fresh()->ses_config_set);
    }

    public function test_the_provisioner_associates_the_configured_set_and_skips_when_unset(): void
    {
        $user = User::factory()->create();

        $this->assertTrue(app(TenantProvisioner::class)->ensure($user));
        $this->assertNotNull($user->fresh()->ses_tenant_at);
        $this->assertNull($user->fresh()->ses_config_set, 'no set configured, nothing to associate');
        $this->assertSame([], $this->callsOfType('associate-set'));

        config(['services.ses.configuration_set' => 'sendscape-v1']);
        $this->assertTrue(app(TenantProvisioner::class)->ensure($user->fresh()));
        $this->assertSame([['associate-set', "user-{$user->id}", 'sendscape-v1']], $this->callsOfType('associate-set'));
        $this->assertSame('sendscape-v1', $user->fresh()->ses_config_set);

        // A refused association never blocks the tenant itself.
        $other = User::factory()->create();
        $this->refuse = ["user-{$other->id}"];
        $this->assertTrue(app(TenantProvisioner::class)->ensure($other));
        $this->assertNotNull($other->fresh()->ses_tenant_at);
        $this->assertNull($other->fresh()->ses_config_set);
    }

    public function test_adding_a_domain_stamps_the_new_users_tenant_with_the_set(): void
    {
        config(['services.ses.configuration_set' => 'sendscape-v1']);
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'kites.my'])->assertCreated();

        $user->refresh();
        $this->assertNotNull($user->ses_tenant_at);
        $this->assertSame('sendscape-v1', $user->ses_config_set);
        $this->assertNotNull(Domain::where('domain', 'kites.my')->first()->ses_tenant_at);
        $this->assertContains(['associate-identity', "user-{$user->id}", 'kites.my'], $this->calls);
    }

    public function test_the_audit_tabulates_ses_resources_against_our_stamps(): void
    {
        $live = $this->stampedUser();
        Domain::create(['user_id' => $live->id, 'domain' => 'live.my', 'verification_status' => 'verified', 'dkim_status' => 'success', 'sending_enabled' => true, 'ses_tenant_at' => now()]);
        $blind = $this->stampedUser();
        Domain::create(['user_id' => $blind->id, 'domain' => 'blind.my', 'verification_status' => 'verified', 'dkim_status' => 'success', 'sending_enabled' => true]);
        $this->resources = [
            // ResourceType as SES really returns it (lowercase, not the SDK enum).
            "user-{$live->id}" => [
                ['type' => 'identity', 'arn' => 'arn:aws:ses:ap-southeast-1:123456789012:identity/live.my'],
                ['type' => 'configuration-set', 'arn' => 'arn:aws:ses:ap-southeast-1:123456789012:configuration-set/sendscape-v1'],
            ],
            "user-{$blind->id}" => [],
        ];

        $this->artisan('ses:tenants:audit', ['--pace' => 0])
            ->expectsOutputToContain("user={$live->id} tenant=user-{$live->id} identities=live.my sets=sendscape-v1 domains=1/1 tenant-sends=yes")
            ->expectsOutputToContain("user={$blind->id} tenant=user-{$blind->id} identities=- sets=- domains=0/1 tenant-sends=no")
            ->expectsOutputToContain('not ours: user-999')
            ->assertExitCode(0);
    }
}
