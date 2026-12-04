<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\User;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * SNS notification topics (Bounce/Complaint/Delivery) must be registered on
 * every SES identity or the domain sends blind: no auto-suppression, no
 * kill-switch stats, no Delivered status. Wired automatically on domain add,
 * healed by verify(), backfilled by domains:sync-notifications.
 */
class DomainNotificationTopicsTest extends TestCase
{
    use RefreshDatabase;

    public array $topicCalls = [];

    public bool $failTopicsPut = false;

    /** Simulates local dev with no SNS_TOPIC_ARN configured. */
    public bool $topicsSkipped = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->topicCalls = [];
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
                if ($this->test->failTopicsPut) {
                    throw new \RuntimeException('AccessDenied: ses:SetIdentityNotificationTopic');
                }
                if ($this->test->topicsSkipped) {
                    return false;
                }

                $this->test->topicCalls[] = $domain;

                return true;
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

            public function deleteEmailIdentity(string $domain): void {}
        };
    }

    protected function pendingDomain(User $user, array $attrs = []): Domain
    {
        return Domain::create(array_merge([
            'user_id' => $user->id,
            'domain' => 'kites.my',
            'verification_status' => 'pending',
        ], $attrs));
    }

    public function test_store_registers_topics_and_stamps_the_domain(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'kites.my'])->assertCreated();

        $this->assertSame(['kites.my'], $this->topicCalls);
        $this->assertNotNull(Domain::where('domain', 'kites.my')->first()->ses_notifications_at);
    }

    public function test_store_survives_a_topics_put_failure(): void
    {
        // Same class as the July IAM incidents: a denied put must never block
        // domain creation - the null timestamp marks it for healing.
        $this->failTopicsPut = true;
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'kites.my'])->assertCreated();

        $this->assertNull(Domain::where('domain', 'kites.my')->first()->ses_notifications_at);
    }

    public function test_store_does_not_stamp_when_no_topic_arn_is_configured(): void
    {
        $this->topicsSkipped = true;
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'kites.my'])->assertCreated();

        $this->assertNull(Domain::where('domain', 'kites.my')->first()->ses_notifications_at);
    }

    public function test_verify_heals_missing_topics(): void
    {
        $user = User::factory()->create();
        $domain = $this->pendingDomain($user);

        Sanctum::actingAs($user);
        $this->postJson("/api/domains/{$domain->id}/verify")->assertOk();

        $this->assertSame(['kites.my'], $this->topicCalls);
        $this->assertNotNull($domain->fresh()->ses_notifications_at);
    }

    public function test_verify_does_not_reput_when_already_stamped(): void
    {
        // Guard for the frontend's 15s auto-poll: no AWS put per check.
        $user = User::factory()->create();
        $stamped = now()->subDay();
        $domain = $this->pendingDomain($user, ['ses_notifications_at' => $stamped]);

        Sanctum::actingAs($user);
        $this->postJson("/api/domains/{$domain->id}/verify")->assertOk();

        $this->assertSame([], $this->topicCalls);
        // Second precision: the DB column drops microseconds.
        $this->assertSame(
            $stamped->toDateTimeString(),
            $domain->fresh()->ses_notifications_at->toDateTimeString(),
        );
    }

    public function test_verify_survives_a_topics_put_failure(): void
    {
        $this->failTopicsPut = true;
        $user = User::factory()->create();
        $domain = $this->pendingDomain($user);

        Sanctum::actingAs($user);
        $this->postJson("/api/domains/{$domain->id}/verify")
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'verified');

        $this->assertNull($domain->fresh()->ses_notifications_at);
    }

    public function test_sync_command_backfills_only_unstamped_domains(): void
    {
        $user = User::factory()->create();
        $this->pendingDomain($user);
        $this->pendingDomain($user, ['domain' => 'done.my', 'ses_notifications_at' => now()]);

        $this->artisan('domains:sync-notifications')->assertSuccessful();

        $this->assertSame(['kites.my'], $this->topicCalls);
        $this->assertNotNull(Domain::where('domain', 'kites.my')->first()->ses_notifications_at);
    }

    public function test_sync_command_force_reputs_everything(): void
    {
        $user = User::factory()->create();
        $this->pendingDomain($user, ['ses_notifications_at' => now()]);

        $this->artisan('domains:sync-notifications', ['--force' => true])->assertSuccessful();

        $this->assertSame(['kites.my'], $this->topicCalls);
    }

    public function test_sync_command_reports_failure_but_keeps_going(): void
    {
        $this->failTopicsPut = true;
        $user = User::factory()->create();
        $this->pendingDomain($user);
        $this->pendingDomain($user, ['domain' => 'second.my']);

        $this->artisan('domains:sync-notifications')->assertFailed();

        $this->assertNull(Domain::where('domain', 'kites.my')->first()->ses_notifications_at);
        $this->assertNull(Domain::where('domain', 'second.my')->first()->ses_notifications_at);
    }
}
