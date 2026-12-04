<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\SendLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The Emails page filters: by sending domain and by date range. Dates are
 * plain Y-m-d in app time (Asia/Kuala_Lumpur) and both ends are inclusive.
 */
class SendLogFilterTest extends TestCase
{
    use RefreshDatabase;

    private function domain(User $user, string $name): Domain
    {
        return Domain::create([
            'user_id' => $user->id,
            'domain' => $name,
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ]);
    }

    private function makeLog(User $user, array $attrs = [], ?\DateTimeInterface $createdAt = null): SendLog
    {
        $log = SendLog::create(array_merge([
            'user_id' => $user->id,
            'from_address' => 'hi@example.com',
            'to_address' => 'dest@x.com',
            'subject' => 'Hi',
            'channel' => 'api',
            'status' => 'accepted',
        ], $attrs));

        if ($createdAt) {
            // created_at is deliberately not fillable; backdate it directly.
            $log->forceFill(['created_at' => $createdAt])->save();
        }

        return $log;
    }

    public function test_filters_by_domain(): void
    {
        $user = User::factory()->create();
        $a = $this->domain($user, 'a.com');
        $b = $this->domain($user, 'b.com');
        $this->makeLog($user, ['domain_id' => $a->id, 'subject' => 'From A']);
        $this->makeLog($user, ['domain_id' => $b->id, 'subject' => 'From B']);
        // Rejections that never resolved a domain carry a null domain_id.
        $this->makeLog($user, ['domain_id' => null, 'status' => 'rejected', 'subject' => 'No domain']);

        Sanctum::actingAs($user);

        $all = $this->getJson('/api/send-logs')->assertOk()->json('data');
        $this->assertCount(3, $all);

        $filtered = $this->getJson("/api/send-logs?domain_id={$a->id}")->assertOk()->json('data');
        $this->assertSame(['From A'], array_column($filtered, 'subject'));
    }

    public function test_another_users_domain_id_returns_nothing(): void
    {
        $user = User::factory()->create();
        $this->makeLog($user, ['domain_id' => $this->domain($user, 'mine.com')->id]);

        $other = User::factory()->create();
        $theirs = $this->domain($other, 'theirs.com');

        Sanctum::actingAs($user);

        $rows = $this->getJson("/api/send-logs?domain_id={$theirs->id}")->assertOk()->json('data');
        $this->assertSame([], $rows);
    }

    public function test_date_range_includes_both_boundary_days(): void
    {
        $user = User::factory()->create();
        $this->makeLog($user, ['subject' => 'before'], now()->subDays(4)->setTime(12, 0));
        $this->makeLog($user, ['subject' => 'start'], now()->subDays(3)->startOfDay());
        $this->makeLog($user, ['subject' => 'middle'], now()->subDays(2)->setTime(9, 30));
        $this->makeLog($user, ['subject' => 'end'], now()->subDay()->setTime(23, 59, 59));
        $this->makeLog($user, ['subject' => 'after'], now());

        Sanctum::actingAs($user);

        $from = now()->subDays(3)->toDateString();
        $to = now()->subDay()->toDateString();
        $rows = $this->getJson("/api/send-logs?from={$from}&to={$to}")->assertOk()->json('data');

        $this->assertEqualsCanonicalizing(['start', 'middle', 'end'], array_column($rows, 'subject'));
    }

    public function test_date_filter_combines_with_status(): void
    {
        $user = User::factory()->create();
        $this->makeLog($user, ['status' => 'bounced', 'subject' => 'old bounce'], now()->subDays(10));
        $this->makeLog($user, ['status' => 'bounced', 'subject' => 'new bounce'], now());
        $this->makeLog($user, ['status' => 'accepted', 'subject' => 'new accept'], now());

        Sanctum::actingAs($user);

        $from = now()->subDay()->toDateString();
        $rows = $this->getJson("/api/send-logs?status=bounced&from={$from}")->assertOk()->json('data');

        $this->assertSame(['new bounce'], array_column($rows, 'subject'));
    }

    public function test_bad_date_is_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/send-logs?from=yesterday')->assertStatus(422);
        $this->getJson('/api/send-logs?to=04-08-2026')->assertStatus(422);
    }

    public function test_per_page_picks_from_the_offered_sizes(): void
    {
        $user = User::factory()->create();
        foreach (range(1, 30) as $i) {
            $this->makeLog($user, ['subject' => "m{$i}"]);
        }

        Sanctum::actingAs($user);

        $this->getJson('/api/send-logs')->assertOk()->assertJsonPath('per_page', 50);
        $page = $this->getJson('/api/send-logs?per_page=25')->assertOk();
        $page->assertJsonPath('per_page', 25)->assertJsonPath('last_page', 2);
        $this->assertCount(25, $page->json('data'));

        // Anything off the list is refused, so a caller cannot ask for 10,000.
        $this->getJson('/api/send-logs?per_page=10000')->assertStatus(422);
    }

    public function test_superadmin_send_log_filters_by_date(): void
    {
        $admin = User::factory()->superadmin()->create();
        $this->makeLog($admin, ['subject' => 'old'], now()->subDays(5));
        $this->makeLog($admin, ['subject' => 'recent'], now());

        Sanctum::actingAs($admin);

        $from = now()->subDay()->toDateString();
        $rows = $this->getJson("/api/superadmin/send-logs?from={$from}")->assertOk()->json('data');

        $this->assertSame(['recent'], array_column($rows, 'subject'));
    }
}
