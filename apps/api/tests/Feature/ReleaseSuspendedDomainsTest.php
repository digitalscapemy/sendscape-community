<?php

namespace Tests\Feature;

use App\Models\AccountRestriction;
use App\Models\Appeal;
use App\Models\BlockedDomain;
use App\Models\Domain;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Services\DomainBlocklist;
use App\Services\SesClient;
use App\Services\SuspendedDomainRelease;
use Aws\Command;
use Aws\Exception\AwsException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * domains:release-suspended - a suspended account's domains leave SES after
 * the grace period but stay on the account, and come back (with new DKIM
 * keys) when the suspension is lifted.
 */
class ReleaseSuspendedDomainsTest extends TestCase
{
    use RefreshDatabase;

    /** domain => ['verified' => bool, 'tokens' => [...]] - what SES holds. */
    public array $identities = [];

    public array $calls = [];

    public bool $failDelete = false;

    public int $minted = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['domains.suspended_release_days' => 30, 'domains.suspended_release_block' => true]);
        Mail::fake();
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
                $n = ++$this->test->minted;
                $this->test->identities[$domain] ??= ['verified' => false, 'tokens' => ["k{$n}a", "k{$n}b", "k{$n}c"]];

                return ['tokens' => $this->test->identities[$domain]['tokens'], 'status' => 'PENDING'];
            }

            public function getIdentity(string $domain): array
            {
                $this->test->calls[] = ['get', $domain];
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

            public function dissociateIdentityFromTenant(string $tenantName, string $domain): void
            {
                $this->test->calls[] = ['dissociate', $domain];
            }

            public function deleteEmailIdentity(string $domain): void
            {
                if ($this->test->failDelete) {
                    throw new AwsException('throttled', new Command('DeleteEmailIdentity'), ['code' => 'TooManyRequestsException']);
                }

                $this->test->calls[] = ['delete', $domain];
                unset($this->test->identities[$domain]);
            }
        };
    }

    protected function suspended(string $ago = '-31 days'): User
    {
        $user = User::factory()->create();
        $user->forceFill(['suspended_at' => now()->modify($ago), 'suspended_reason' => 'Spam complaints'])->save();

        return $user->fresh();
    }

    protected function verifiedDomain(User $user, string $name): Domain
    {
        $this->identities[$name] = ['verified' => true, 'tokens' => ['old1', 'old2', 'old3']];

        $row = Domain::create(['user_id' => $user->id, 'domain' => $name, 'verification_status' => 'pending']);
        $row->forceFill([
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'dkim_tokens' => ['old1', 'old2', 'old3'],
            'sending_enabled' => true,
            'verified_at' => now()->subMonths(3),
            'ses_tenant_at' => now()->subMonths(3),
            'ses_notifications_at' => now()->subMonths(3),
        ])->save();

        return $row->fresh();
    }

    protected function release(array $options = []): void
    {
        $this->artisan('domains:release-suspended', $options + ['--pace' => 0])->assertSuccessful();
    }

    public function test_it_releases_the_identity_but_keeps_the_domain_on_the_account(): void
    {
        $user = $this->suspended();
        $row = $this->verifiedDomain($user, 'spammy.com');

        $this->release();

        $this->assertArrayNotHasKey('spammy.com', $this->identities);

        $row = $row->fresh();
        $this->assertNotNull($row, 'the row stays on the account');
        $this->assertFalse($row->trashed());
        $this->assertNotNull($row->ses_released_at);
        $this->assertSame('pending', $row->verification_status);
        $this->assertFalse($row->sending_enabled);
        $this->assertNull($row->ses_tenant_at);
        $this->assertNull($row->auto_delete_at, 'never put on the unverified removal clock');

        // Verified = proved DNS control: blocked so a fresh account cannot
        // re-verify it now that the slot is free.
        $block = BlockedDomain::where('domain', 'spammy.com')->first();
        $this->assertNotNull($block);
        $this->assertSame(SuspendedDomainRelease::blockReason($user), $block->reason);

        $this->assertTrue(SecurityEvent::where('event', 'domain.ses_released')->where('user_id', $user->id)->exists());
    }

    public function test_nothing_happens_inside_the_grace_period(): void
    {
        $user = $this->suspended('-10 days');
        $row = $this->verifiedDomain($user, 'recent.com');

        $this->release();

        $this->assertArrayHasKey('recent.com', $this->identities);
        $this->assertNull($row->fresh()->ses_released_at);
        $this->assertSame('verified', $row->fresh()->verification_status);
    }

    public function test_active_accounts_are_never_touched(): void
    {
        $row = $this->verifiedDomain(User::factory()->create(), 'fine.com');

        $this->release();

        $this->assertArrayHasKey('fine.com', $this->identities);
        $this->assertNull($row->fresh()->ses_released_at);
    }

    public function test_an_open_appeal_holds_the_release(): void
    {
        $user = $this->suspended();
        $row = $this->verifiedDomain($user, 'appealing.com');
        $restriction = AccountRestriction::where('user_id', $user->id)->where('type', AccountRestriction::SUSPEND)->firstOrFail();

        (new Appeal)->forceFill([
            'reference' => 'APL-TEST1',
            'user_id' => $user->id,
            'restriction_id' => $restriction->id,
            'status' => Appeal::PENDING,
            'cause' => 'It was a mistake.',
        ])->save();

        $this->release();

        $this->assertArrayHasKey('appealing.com', $this->identities);
        $this->assertNull($row->fresh()->ses_released_at);
    }

    public function test_dry_run_changes_nothing(): void
    {
        $user = $this->suspended();
        $row = $this->verifiedDomain($user, 'dry.com');

        $this->release(['--dry-run' => true]);

        $this->assertArrayHasKey('dry.com', $this->identities);
        $this->assertNull($row->fresh()->ses_released_at);
        $this->assertSame(0, BlockedDomain::count());
    }

    public function test_a_refused_delete_leaves_the_row_unmarked_for_the_next_run(): void
    {
        $user = $this->suspended();
        $row = $this->verifiedDomain($user, 'retry.com');

        $this->failDelete = true;
        $this->release();
        $this->assertNull($row->fresh()->ses_released_at);
        $this->assertSame('verified', $row->fresh()->verification_status);

        $this->failDelete = false;
        $this->release();
        $this->assertNotNull($row->fresh()->ses_released_at);
        $this->assertArrayNotHasKey('retry.com', $this->identities);
    }

    public function test_released_rows_are_picked_once_and_skipped_by_the_poll(): void
    {
        $user = $this->suspended();
        $this->verifiedDomain($user, 'once.com');

        $this->release();
        $this->calls = [];
        $this->release();
        $this->artisan('domains:poll')->assertSuccessful();

        $this->assertSame([], $this->calls, 'no SES call for a released row');
    }

    public function test_a_new_account_cannot_take_the_released_domain(): void
    {
        $this->verifiedDomain($this->suspended(), 'taken.com');
        $this->release();

        $other = User::factory()->create(['email_verified_at' => now()]);
        Sanctum::actingAs($other);

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'taken.com'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'domain_blocked');
    }

    public function test_a_shared_identity_is_not_torn_down_under_another_account(): void
    {
        // The other account owns the verified identity; the suspended one only
        // holds a pending (claimed) row for the same name.
        $owner = User::factory()->create();
        $this->verifiedDomain($owner, 'shared.com');

        $suspended = $this->suspended();
        $claimed = Domain::create(['user_id' => $suspended->id, 'domain' => 'shared.com', 'verification_status' => 'pending']);

        $this->release();

        $this->assertArrayHasKey('shared.com', $this->identities, "the owner's identity survives");
        $this->assertNotNull($claimed->fresh()->ses_released_at);
        $this->assertSame(0, BlockedDomain::count(), 'a pending row never proved DNS control');
    }

    public function test_lifting_the_suspension_unblocks_and_the_next_check_reconnects_with_new_keys(): void
    {
        $user = $this->suspended();
        $row = $this->verifiedDomain($user, 'comeback.com');
        $this->release();

        // An operator's own block on some other domain is not ours to lift.
        app(DomainBlocklist::class)->block('unrelated.com', DomainBlocklist::KIND_SENDING, 'operator decision');

        $user->forceFill(['suspended_at' => null, 'suspended_reason' => null])->save();

        $this->assertFalse(BlockedDomain::where('domain', 'comeback.com')->exists());
        $this->assertTrue(BlockedDomain::where('domain', 'unrelated.com')->exists());
        $this->assertNotNull($row->fresh()->ses_released_at, 'nothing re-created until the customer checks');
        $this->assertArrayNotHasKey('comeback.com', $this->identities);

        Sanctum::actingAs($user->fresh());
        $this->getJson("/api/domains/{$row->id}")
            ->assertOk()
            ->assertJsonPath('data.released_at', fn ($v) => $v !== null);

        $this->postJson("/api/domains/{$row->id}/verify")
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'pending')
            ->assertJsonPath('data.released_at', null);

        $row = $row->fresh();
        $this->assertArrayHasKey('comeback.com', $this->identities);
        $this->assertNotSame(['old1', 'old2', 'old3'], $row->dkim_tokens, 'fresh DKIM keys');
        $this->assertNull($row->ses_released_at);
    }

    public function test_an_operator_block_survives_the_lift(): void
    {
        $user = $this->suspended();
        $this->verifiedDomain($user, 'ops.com');

        // Blocked by an operator BEFORE the sweep: the sweep adds nothing,
        // so the lift must not remove the operator's entry.
        app(DomainBlocklist::class)->block('ops.com', DomainBlocklist::KIND_SENDING, 'phishing');
        $this->release();

        $user->forceFill(['suspended_at' => null, 'suspended_reason' => null])->save();

        $this->assertSame('phishing', BlockedDomain::where('domain', 'ops.com')->value('reason'));
    }

    public function test_the_sweep_can_be_switched_off(): void
    {
        config(['domains.suspended_release_days' => 0]);
        $row = $this->verifiedDomain($this->suspended('-400 days'), 'off.com');

        $this->release();

        $this->assertNull($row->fresh()->ses_released_at);
    }
    public function test_health_shows_the_suspended_account_when_its_domains_will_be_released(): void
    {
        config(['domains.suspended_release_days' => 7]);
        $user = $this->suspended('-2 days');
        $this->verifiedDomain($user, 'grace.com');
        Sanctum::actingAs($user);

        $release = $this->getJson('/api/health')->assertOk()->json('data.domain_release');

        $this->assertSame(7, $release['days']);
        $this->assertFalse($release['on_hold']);
        $this->assertSame(1, $release['pending']);
        $this->assertSame(0, $release['released']);
        $this->assertEqualsWithDelta($user->suspended_at->copy()->addDays(7)->timestamp, strtotime($release['release_at']), 2);
    }

    public function test_health_says_an_open_appeal_holds_the_release_and_reports_released_domains(): void
    {
        config(['domains.suspended_release_days' => 7]);
        $user = $this->suspended('-8 days');
        $this->verifiedDomain($user, 'gone.com');
        $this->release();
        Sanctum::actingAs($user);

        $this->getJson('/api/health')
            ->assertJsonPath('data.domain_release.pending', 0)
            ->assertJsonPath('data.domain_release.released', 1);

        $restriction = AccountRestriction::where('user_id', $user->id)->where('type', AccountRestriction::SUSPEND)->firstOrFail();
        (new Appeal)->forceFill([
            'reference' => 'APL-TEST2', 'user_id' => $user->id, 'restriction_id' => $restriction->id,
            'status' => Appeal::PENDING, 'cause' => 'Please review.',
        ])->save();

        $this->getJson('/api/health')->assertJsonPath('data.domain_release.on_hold', true);
    }

    public function test_health_has_no_release_block_for_active_accounts(): void
    {
        $user = User::factory()->create();
        $this->verifiedDomain($user, 'active.com');
        Sanctum::actingAs($user);

        $this->getJson('/api/health')->assertOk()->assertJsonPath('data.domain_release', null);
    }
}
