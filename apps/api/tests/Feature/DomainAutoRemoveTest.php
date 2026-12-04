<?php

namespace Tests\Feature;

use App\Mail\DomainAutoRemoved;
use App\Mail\DomainExpiring;
use App\Models\Domain;
use App\Models\User;
use App\Services\SesClient;
use Aws\Command;
use Aws\Exception\AwsException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Unverified domains get a deadline, a warning email before it, and are then
 * removed from the account and from SES (domains:prune-unverified).
 */
class DomainAutoRemoveTest extends TestCase
{
    use RefreshDatabase;

    /** domain => ['verified' => bool, 'tokens' => [...]] - what SES holds. */
    public array $identities = [];

    public array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['domains.unverified_ttl_days' => 14, 'domains.unverified_warning_days' => 3]);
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
                $this->test->identities[$domain] ??= ['verified' => false, 'tokens' => ['a', 'b', 'c']];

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

            public function setMailFromDomain(string $domain, string $mailFromDomain): void {}

            public function setNotificationTopics(string $domain): bool
            {
                return true;
            }

            public function associateIdentityWithTenant(string $tenantName, string $domain): bool
            {
                return true;
            }

            public function dissociateIdentityFromTenant(string $tenantName, string $domain): void {}

            public function deleteEmailIdentity(string $domain): void
            {
                $this->test->calls[] = ['delete', $domain];
                unset($this->test->identities[$domain]);
            }
        };
    }

    protected function pending(User $user, string $domain, ?string $deadline = null): Domain
    {
        $this->identities[$domain] ??= ['verified' => false, 'tokens' => ['a', 'b', 'c']];

        $row = Domain::create(['user_id' => $user->id, 'domain' => $domain, 'verification_status' => 'pending']);

        if ($deadline) {
            $row->forceFill(['auto_delete_at' => now()->modify($deadline)])->save();
        }

        return $row->fresh();
    }

    public function test_a_new_domain_gets_a_deadline_shown_on_the_domain(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $id = $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'fresh.com'])->assertCreated()->json('data.id');

        $deadline = Domain::find($id)->auto_delete_at;
        $this->assertNotNull($deadline);
        $this->assertEqualsWithDelta(now()->addDays(14)->timestamp, $deadline->timestamp, 5);

        $this->getJson("/api/domains/{$id}")->assertJsonPath('data.auto_delete_at', fn ($v) => $v !== null);
    }

    public function test_verifying_clears_the_deadline_for_good(): void
    {
        $user = User::factory()->create();
        $row = $this->pending($user, 'mine.com');
        $this->identities['mine.com']['verified'] = true;

        Sanctum::actingAs($user);
        $this->postJson("/api/domains/{$row->id}/verify")
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'verified')
            ->assertJsonPath('data.auto_delete_at', null);

        $this->assertNull($row->fresh()->auto_delete_at);

        // DNS breaks later: back to pending, but never on the removal clock.
        $this->identities['mine.com']['verified'] = false;
        $this->postJson("/api/domains/{$row->id}/verify")->assertJsonPath('data.verification_status', 'pending');
        $this->assertNull($row->fresh()->auto_delete_at);

        $row->fresh()->forceFill(['created_at' => now()->subYear()])->save();
        $this->artisan('domains:prune-unverified')->assertSuccessful();
        $this->assertNotNull($row->fresh());
    }

    public function test_warns_once_before_the_deadline(): void
    {
        $user = User::factory()->create();
        $soon = $this->pending($user, 'soon.com', '+2 days');
        $later = $this->pending($user, 'later.com', '+10 days');

        $this->artisan('domains:prune-unverified')->assertSuccessful();
        $this->artisan('domains:prune-unverified')->assertSuccessful();

        Mail::assertQueued(DomainExpiring::class, 1);
        Mail::assertQueued(DomainExpiring::class, fn (DomainExpiring $m) => $m->domain->is($soon));
        $this->assertNotNull($soon->fresh());
        $this->assertNotNull($later->fresh());
    }

    public function test_removes_from_the_account_and_ses_after_the_deadline(): void
    {
        $user = User::factory()->create();
        $row = $this->pending($user, 'gone.com', '-1 hour');

        $this->artisan('domains:prune-unverified')->assertSuccessful();

        $this->assertSoftDeleted('domains', ['id' => $row->id]);
        $this->assertContains(['delete', 'gone.com'], $this->calls);
        Mail::assertQueued(DomainAutoRemoved::class, fn (DomainAutoRemoved $m) => $m->domain->domain === 'gone.com');
        $this->assertDatabaseHas('security_events', ['event' => 'domain.auto_removed', 'user_id' => $user->id]);

        // The customer sees it in their activity feed.
        Sanctum::actingAs($user);
        $this->getJson('/api/settings/security-events')->assertJsonFragment(['event' => 'domain.auto_removed']);
    }

    public function test_removal_keeps_the_ses_identity_another_account_still_uses(): void
    {
        $owner = User::factory()->create();
        $this->identities['shared.com'] = ['verified' => true, 'tokens' => ['o1', 'o2', 'o3']];
        Domain::create([
            'user_id' => $owner->id, 'domain' => 'shared.com', 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);

        $squatter = User::factory()->create();
        $row = $this->pending($squatter, 'shared.com', '-1 hour');

        $this->artisan('domains:prune-unverified')->assertSuccessful();

        $this->assertSoftDeleted('domains', ['id' => $row->id]);
        $this->assertNotContains(['delete', 'shared.com'], $this->calls);
        $this->assertTrue($this->identities['shared.com']['verified']);
    }

    public function test_a_failed_ses_delete_keeps_the_row_for_the_next_run(): void
    {
        $user = User::factory()->create();
        $row = $this->pending($user, 'stuck.com', '-1 hour');

        $this->app->instance(SesClient::class, new class extends SesClient
        {
            public function __construct() {}

            public function forRegion(?string $region): static
            {
                return $this;
            }

            public function dissociateIdentityFromTenant(string $tenantName, string $domain): void {}

            public function deleteEmailIdentity(string $domain): void
            {
                throw new AwsException('denied', new Command('DeleteEmailIdentity'), ['code' => 'AccessDeniedException']);
            }
        });

        $this->artisan('domains:prune-unverified')->assertSuccessful();

        $this->assertNotNull($row->fresh());
        Mail::assertNotQueued(DomainAutoRemoved::class);
    }

    public function test_dry_run_changes_nothing(): void
    {
        $user = User::factory()->create();
        $row = $this->pending($user, 'dry.com', '-1 hour');
        $this->pending($user, 'warn.com', '+1 day');

        $this->artisan('domains:prune-unverified --dry-run')->assertSuccessful();

        $this->assertNotNull($row->fresh());
        $this->assertSame([], $this->calls);
        Mail::assertNothingQueued();
    }

    public function test_re_adding_a_removed_domain_starts_a_new_deadline(): void
    {
        $user = User::factory()->create();
        $row = $this->pending($user, 'again.com', '-1 hour');
        $this->artisan('domains:prune-unverified')->assertSuccessful();
        $this->assertSoftDeleted('domains', ['id' => $row->id]);

        Sanctum::actingAs($user);
        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'again.com'])->assertCreated();

        $restored = Domain::find($row->id);
        $this->assertNotNull($restored);
        $this->assertTrue($restored->auto_delete_at->isFuture());
        $this->assertEqualsWithDelta(now()->addDays(14)->timestamp, $restored->auto_delete_at->timestamp, 5);
    }

    public function test_ttl_zero_switches_it_off(): void
    {
        config(['domains.unverified_ttl_days' => 0]);
        $user = User::factory()->create();

        $row = Domain::create(['user_id' => $user->id, 'domain' => 'off.com', 'verification_status' => 'pending']);
        $this->assertNull($row->fresh()->auto_delete_at);

        $row->forceFill(['auto_delete_at' => now()->subDay()])->save();
        $this->artisan('domains:prune-unverified')->assertSuccessful();
        $this->assertNotNull($row->fresh());
    }
}
