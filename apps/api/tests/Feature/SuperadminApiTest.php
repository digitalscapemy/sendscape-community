<?php

namespace Tests\Feature;

use App\Exceptions\SendRejected;
use App\Models\Domain;
use App\Models\QuotaCounter;
use App\Models\SecurityEvent;
use App\Models\SendLog;
use App\Models\User;
use App\Services\SendCore;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperadminApiTest extends TestCase
{
    use RefreshDatabase;

    protected function admin(): User
    {
        $admin = User::factory()->superadmin()->create();
        Sanctum::actingAs($admin);

        return $admin;
    }

    public function test_guest_gets_401(): void
    {
        $this->getJson('/api/superadmin/users')->assertStatus(401);
    }

    public function test_regular_user_gets_403_on_every_route(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/superadmin/stats')->assertStatus(403);
        $this->getJson('/api/superadmin/delivery-health')->assertStatus(403);
        $this->getJson('/api/superadmin/users')->assertStatus(403);
        $this->getJson("/api/superadmin/users/{$user->id}")->assertStatus(403);
        $this->patchJson("/api/superadmin/users/{$user->id}", [])->assertStatus(403);
        $this->postJson("/api/superadmin/users/{$user->id}/pause", ['reason' => 'x'])->assertStatus(403);
        $this->postJson("/api/superadmin/users/{$user->id}/unpause")->assertStatus(403);
        $this->postJson("/api/superadmin/users/{$user->id}/verify-email")->assertStatus(403);
        $this->getJson('/api/superadmin/send-logs')->assertStatus(403);
    }

    public function test_admin_can_mark_an_email_verified_and_it_opens_the_gate(): void
    {
        $target = User::factory()->create(['email_verified_at' => null]);

        // The gate is real before the bypass.
        Sanctum::actingAs($target);
        $this->postJson('/api/api-keys', ['name' => 'k'])
            ->assertStatus(403)->assertJsonPath('error', 'email_unverified');

        $this->admin();
        $this->postJson("/api/superadmin/users/{$target->id}/verify-email")
            ->assertOk()
            ->assertJsonPath('data.id', $target->id);

        $target->refresh();
        $this->assertNotNull($target->email_verified_at);
        $this->assertDatabaseHas('security_events', [
            'user_id' => $target->id,
            'event' => 'admin.email_verified',
            'actor_type' => 'superadmin',
        ]);

        // Second call is a no-op: original timestamp kept, no second audit row.
        $first = $target->email_verified_at;
        $this->travel(1)->hours();
        $this->postJson("/api/superadmin/users/{$target->id}/verify-email")->assertOk();
        $this->assertTrue($first->equalTo($target->fresh()->email_verified_at));
        $this->assertSame(1, SecurityEvent::where('user_id', $target->id)->where('event', 'admin.email_verified')->count());

        // ...and the customer can now do the gated thing.
        Sanctum::actingAs($target->fresh());
        $this->postJson('/api/api-keys', ['name' => 'k'])->assertCreated();
    }

    public function test_admin_can_verify_their_own_account(): void
    {
        $admin = User::factory()->superadmin()->create(['email_verified_at' => null]);
        Sanctum::actingAs($admin);

        $this->postJson("/api/superadmin/users/{$admin->id}/verify-email")->assertOk();
        $this->assertNotNull($admin->fresh()->email_verified_at);

        // actingAs() pins one model instance for the whole test; a real
        // request loads the user fresh, which is what the dashboard's
        // refreshMe() relies on.
        Sanctum::actingAs($admin->fresh());
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.email_verified', true);
    }

    public function test_admin_lists_users_with_usage(): void
    {
        $this->admin();
        $target = User::factory()->create(['email' => 'target@example.com', 'daily_limit' => 150]);
        QuotaCounter::create([
            'user_id' => $target->id,
            'period' => 'day',
            'period_key' => QuotaCounter::dayKey(),
            'count' => 7,
        ]);

        $row = collect($this->getJson('/api/superadmin/users')->assertOk()->json('data'))
            ->firstWhere('email', 'target@example.com');

        $this->assertNotNull($row);
        $this->assertSame(7, $row['sends_today']);
        $this->assertSame(150, $row['daily_limit']);
        $this->assertArrayNotHasKey('password', $row);
        $this->assertArrayNotHasKey('google_id', $row);
    }

    public function test_search_filters_users(): void
    {
        $this->admin();
        User::factory()->create(['email' => 'findme@example.com']);
        User::factory()->create(['email' => 'other@example.com']);

        $emails = collect($this->getJson('/api/superadmin/users?search=findme')->assertOk()->json('data'))
            ->pluck('email');

        $this->assertTrue($emails->contains('findme@example.com'));
        $this->assertFalse($emails->contains('other@example.com'));
    }

    public function test_admin_sees_user_detail(): void
    {
        $this->admin();
        $target = User::factory()->create(['daily_limit' => 150]);
        Domain::create([
            'user_id' => $target->id,
            'domain' => 'example.com',
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ]);
        SendLog::create([
            'user_id' => $target->id,
            'from_address' => 'a@example.com',
            'to_address' => 'b@dest.com',
            'subject' => 'Hi',
            'channel' => 'api',
            'status' => 'accepted',
        ]);

        $data = $this->getJson("/api/superadmin/users/{$target->id}")->assertOk()->json('data');

        $this->assertSame($target->email, $data['user']['email']);
        $this->assertSame(150, $data['quota']['day']['limit']);
        $this->assertCount(1, $data['domains']);
        $this->assertCount(1, $data['recent_sends']);
    }

    public function test_admin_updates_limits(): void
    {
        $this->admin();
        $target = User::factory()->create();

        $this->patchJson("/api/superadmin/users/{$target->id}", [
            'daily_limit' => 500,
            'monthly_limit' => 10000,
            'contact_limit' => 2500,
        ])->assertOk();

        $target->refresh();
        $this->assertSame(500, $target->daily_limit);
        $this->assertSame(10000, $target->monthly_limit);
        $this->assertSame(2500, $target->contact_limit);
        $this->assertDatabaseHas('security_events', ['user_id' => $target->id, 'event' => 'admin.limits_changed']);
    }

    public function test_update_rejects_invalid_values(): void
    {
        $this->admin();
        $target = User::factory()->create();

        $this->patchJson("/api/superadmin/users/{$target->id}", ['daily_limit' => -5])
            ->assertStatus(422);
        $this->patchJson("/api/superadmin/users/{$target->id}", ['daily_limit' => 'lots'])
            ->assertStatus(422);
    }

    public function test_pause_requires_reason_and_blocks_sending(): void
    {
        $this->admin();
        $target = User::factory()->create();
        Domain::create([
            'user_id' => $target->id,
            'domain' => 'example.com',
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ]);

        $this->postJson("/api/superadmin/users/{$target->id}/pause", [])->assertStatus(422);

        $this->postJson("/api/superadmin/users/{$target->id}/pause", ['reason' => 'complaint spike'])
            ->assertOk();

        $target->refresh();
        $this->assertTrue($target->is_paused);
        $this->assertSame('complaint spike', $target->paused_reason);

        // The kill switch must actually stop the pipeline, not just flip a flag.
        $core = new SendCore($this->fakeSes());
        $this->expectException(SendRejected::class);
        $core->send($target, [
            'from' => 'hello@example.com',
            'to' => ['user@dest.com'],
            'subject' => 'Hi',
            'html' => '<p>Hi</p>',
        ]);
    }

    public function test_unpause_clears_reason(): void
    {
        $this->admin();
        $target = User::factory()->create(['is_paused' => true, 'paused_reason' => 'abuse']);

        $this->postJson("/api/superadmin/users/{$target->id}/unpause")->assertOk();

        $target->refresh();
        $this->assertFalse($target->is_paused);
        $this->assertNull($target->paused_reason);
    }

    public function test_register_cannot_mass_assign_superadmin(): void
    {
        $this->postJson('/api/auth/register', ['accept_terms' => true,
            'name' => 'Sneaky',
            'email' => 'sneaky@example.com',
            'password' => 'password123',
            'is_superadmin' => true,
        ])->assertStatus(201);

        $this->assertFalse(User::where('email', 'sneaky@example.com')->first()->is_superadmin);
    }

    public function test_global_send_log_filters_by_user(): void
    {
        $this->admin();
        [$a, $b] = User::factory()->count(2)->create();
        SendLog::create([
            'user_id' => $a->id,
            'from_address' => 'a@example.com',
            'to_address' => 'x@dest.com',
            'subject' => 'From A',
            'channel' => 'api',
            'status' => 'accepted',
        ]);
        SendLog::create([
            'user_id' => $b->id,
            'from_address' => 'b@example.com',
            'to_address' => 'y@dest.com',
            'subject' => 'From B',
            'channel' => 'smtp',
            'status' => 'accepted',
        ]);

        $all = $this->getJson('/api/superadmin/send-logs')->assertOk()->json('data');
        $this->assertCount(2, $all);
        // Both created in the same second, so order is not guaranteed - assert
        // the owning user is eager-loaded on each row instead.
        $emails = collect($all)->pluck('user.email');
        $this->assertTrue($emails->contains($a->email));
        $this->assertTrue($emails->contains($b->email));

        $filtered = $this->getJson("/api/superadmin/send-logs?user_id={$a->id}")->assertOk()->json('data');
        $this->assertCount(1, $filtered);
        $this->assertSame('From A', $filtered[0]['subject']);
    }

    /** A fake SES client so the pipeline runs without AWS. */
    protected function fakeSes(): SesClient
    {
        return new class extends SesClient
        {
            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                return 'fake-message-id';
            }
        };
    }
}
