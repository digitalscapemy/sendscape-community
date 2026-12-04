<?php

namespace Tests\Feature;

use App\Models\Broadcast;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperadminBroadcastTest extends TestCase
{
    use RefreshDatabase;

    private function broadcast(User $user, array $attrs = [], ?int $seconds = null, int $sent = 0): Broadcast
    {
        $b = Broadcast::create(['user_id' => $user->id, 'from_address' => 'news@example.com', 'subject' => 'Hi'] + $attrs);

        $fill = ['sent_count' => $sent];
        if ($seconds !== null) {
            $fill['started_at'] = now()->subSeconds($seconds);
            $fill['sent_at'] = now();
        }
        $b->forceFill($fill)->save();

        return $b->fresh();
    }

    public function test_only_superadmins_can_list_broadcasts(): void
    {
        $this->getJson('/api/superadmin/broadcasts')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/superadmin/broadcasts')->assertForbidden();
        $this->getJson('/api/superadmin/broadcasts/summary')->assertForbidden();
    }

    public function test_list_shows_duration_and_speed_and_hides_drafts_by_default(): void
    {
        $this->freezeTime();
        Sanctum::actingAs(User::factory()->superadmin()->create());
        $user = User::factory()->create(['email' => 'acme@example.com']);

        $this->broadcast($user, ['status' => 'sent'], seconds: 600, sent: 3000);
        $this->broadcast($user, ['status' => 'draft']);

        $rows = $this->getJson('/api/superadmin/broadcasts')->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame(600, $rows[0]['duration_seconds']);
        $this->assertEquals(300.0, $rows[0]['per_minute']);
        $this->assertSame('acme@example.com', $rows[0]['user']['email']);

        $this->assertCount(1, $this->getJson('/api/superadmin/broadcasts?status=draft')->json('data'));
    }

    public function test_a_broadcast_still_sending_counts_up_from_its_start(): void
    {
        $this->freezeTime();
        Sanctum::actingAs(User::factory()->superadmin()->create());
        $b = $this->broadcast(User::factory()->create(), ['status' => 'sending']);
        $b->forceFill(['started_at' => now()->subSeconds(90)])->save();

        $row = $this->getJson('/api/superadmin/broadcasts')->json('data.0');

        $this->assertSame(90, $row['duration_seconds']);
        $this->assertNull($row['finished_at']);
    }

    public function test_filters_by_user_and_domain(): void
    {
        Sanctum::actingAs(User::factory()->superadmin()->create());
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $domain = Domain::create(['user_id' => $alice->id, 'domain' => 'alice.example']);

        $this->broadcast($alice, ['status' => 'sent', 'domain_id' => $domain->id], 60, 10);
        $this->broadcast($bob, ['status' => 'sent'], 60, 10);

        $this->assertCount(1, $this->getJson("/api/superadmin/broadcasts?user_id={$bob->id}")->json('data'));
        $rows = $this->getJson("/api/superadmin/broadcasts?domain_id={$domain->id}")->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame('alice.example', $rows[0]['domain']['domain']);
    }

    public function test_summary_groups_finished_broadcasts_by_user_or_domain(): void
    {
        Sanctum::actingAs(User::factory()->superadmin()->create());
        $alice = User::factory()->create(['email' => 'alice@example.com']);
        $bob = User::factory()->create(['email' => 'bob@example.com']);
        $domain = Domain::create(['user_id' => $alice->id, 'domain' => 'alice.example']);

        $this->broadcast($alice, ['status' => 'sent', 'domain_id' => $domain->id], 120, 600);
        $this->broadcast($alice, ['status' => 'sent', 'domain_id' => $domain->id], 60, 300);
        $this->broadcast($bob, ['status' => 'sent'], 30, 30);
        // Still sending: no end yet, so it stays out of the duration maths.
        $this->broadcast($bob, ['status' => 'sending'])->forceFill(['started_at' => now()->subHour()])->save();

        $data = $this->getJson('/api/superadmin/broadcasts/summary?group=user')->assertOk()->json('data');

        $this->assertSame(3, $data['totals']['broadcasts']);
        $this->assertSame(210, $data['totals']['total_seconds']);
        $this->assertSame('alice@example.com', $data['groups'][0]['label']);
        $this->assertSame(2, $data['groups'][0]['broadcasts']);
        $this->assertSame(90, $data['groups'][0]['avg_seconds']);
        $this->assertSame(120, $data['groups'][0]['max_seconds']);
        $this->assertEquals(300.0, $data['groups'][0]['per_minute']);

        $byDomain = $this->getJson('/api/superadmin/broadcasts/summary?group=domain')->json('data.groups');
        $this->assertCount(1, $byDomain);
        $this->assertSame('alice.example', $byDomain[0]['label']);
        $this->assertSame('alice@example.com', $byDomain[0]['sub']);
    }
}
