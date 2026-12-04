<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\SendLog;
use App\Models\User;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DomainDeleteTest extends TestCase
{
    use RefreshDatabase;

    public array $sesCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sesCalls = [];
        $this->app->instance(SesClient::class, $this->fakeSes());
    }

    /** Records which SES calls fire and returns canned DKIM tokens. */
    protected function fakeSes(): SesClient
    {
        $test = $this;

        return new class($test) extends SesClient
        {
            public function __construct(protected $test) {}

            public function createDomainIdentity(string $domain): array
            {
                $this->test->sesCalls[] = ['create', $domain];

                return ['tokens' => ['tok1', 'tok2', 'tok3'], 'status' => 'PENDING'];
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

    public function test_destroy_soft_deletes_and_removes_ses_identity(): void
    {
        $user = User::factory()->create();
        $domain = Domain::create([
            'user_id' => $user->id,
            'domain' => 'acme-shop.com',
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
        ]);
        $log = SendLog::create([
            'user_id' => $user->id,
            'domain_id' => $domain->id,
            'from_address' => 'hi@acme-shop.com',
            'to_address' => 'dest@x.com',
            'subject' => 'Hi',
            'channel' => 'api',
            'status' => 'accepted',
        ]);

        Sanctum::actingAs($user);
        $this->deleteJson("/api/domains/{$domain->id}")->assertOk();

        $this->assertContains(['delete', 'acme-shop.com'], $this->sesCalls);
        $this->assertSoftDeleted('domains', ['id' => $domain->id]);
        // Soft delete preserves the report linkage instead of nulling it.
        $this->assertSame($domain->id, $log->fresh()->domain_id);
    }

    public function test_destroy_is_authorized_to_owner(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $domain = Domain::create(['user_id' => $owner->id, 'domain' => 'acme-shop.com']);

        Sanctum::actingAs($other);
        $this->deleteJson("/api/domains/{$domain->id}")->assertNotFound();

        $this->assertDatabaseHas('domains', ['id' => $domain->id, 'deleted_at' => null]);
    }

    public function test_readding_a_deleted_domain_restores_it(): void
    {
        $user = User::factory()->create();
        $domain = Domain::create(['user_id' => $user->id, 'domain' => 'acme-shop.com']);

        Sanctum::actingAs($user);
        $this->deleteJson("/api/domains/{$domain->id}")->assertOk();
        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'acme-shop.com'])->assertCreated();

        // Same row restored (no unique-constraint violation, no duplicate row).
        $this->assertSame(1, Domain::withTrashed()->where('domain', 'acme-shop.com')->count());
        $restored = Domain::where('domain', 'acme-shop.com')->first();
        $this->assertNotNull($restored);
        $this->assertSame($domain->id, $restored->id);
        $this->assertSame('pending', $restored->verification_status);
    }
}
