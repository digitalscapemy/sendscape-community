<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\SendLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StatsApiTest extends TestCase
{
    use RefreshDatabase;

    private function makeLog(User $user, string $status, \DateTimeInterface $createdAt, array $attrs = []): SendLog
    {
        $log = SendLog::create(array_merge([
            'user_id' => $user->id,
            'from_address' => 'hi@example.com',
            'to_address' => 'dest@x.com',
            'subject' => 'Hi',
            'channel' => 'api',
            'status' => $status,
        ], $attrs));
        // created_at is deliberately not fillable; backdate it directly.
        $log->forceFill(['created_at' => $createdAt])->save();

        return $log;
    }

    public function test_guest_gets_401(): void
    {
        $this->getJson('/api/stats/sends')->assertStatus(401);
    }

    public function test_default_range_is_seven_zero_filled_days_ending_today(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $data = $this->getJson('/api/stats/sends')->assertOk()->json('data');

        $this->assertSame(7, $data['range']);
        $this->assertCount(7, $data['days']);
        $this->assertSame(now()->toDateString(), end($data['days']));
        $this->assertSame(now()->subDays(6)->toDateString(), $data['days'][0]);
        foreach (['accepted', 'delivered', 'bounced', 'complained'] as $status) {
            $this->assertSame(array_fill(0, 7, 0), $data['series'][$status]);
        }
        $this->assertSame(0, $data['totals']['sent']);
        $this->assertSame(0, $data['totals']['delivery_rate']);
        $this->assertSame(0, $data['previous']['sent']);
    }

    public function test_groups_by_day_and_status(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->makeLog($user, 'delivered', now()->subDays(2)->setTime(10, 0));
        $this->makeLog($user, 'delivered', now()->subDays(2)->setTime(11, 0));
        $this->makeLog($user, 'bounced', now()->subDays(2)->setTime(12, 0));
        $this->makeLog($user, 'delivered', now()->subDay()->setTime(9, 0));
        $this->makeLog($user, 'complained', now()->setTime(1, 0));

        $data = $this->getJson('/api/stats/sends')->assertOk()->json('data');

        $this->assertSame([0, 0, 0, 0, 2, 1, 0], $data['series']['delivered']);
        $this->assertSame([0, 0, 0, 0, 1, 0, 0], $data['series']['bounced']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 1], $data['series']['complained']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 0], $data['series']['accepted']);

        $this->assertSame(5, $data['totals']['sent']);
        $this->assertSame(3, $data['totals']['delivered']);
        $this->assertSame(1, $data['totals']['bounced']);
        $this->assertSame(1, $data['totals']['complained']);
        $this->assertSame(0.6, $data['totals']['delivery_rate']);
        $this->assertSame(0.2, $data['totals']['bounce_rate']);
    }

    public function test_delayed_rows_are_their_own_series_inside_sent(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->makeLog($user, 'delayed', now()->setTime(2, 0));
        $this->makeLog($user, 'delivered', now()->setTime(3, 0));

        $data = $this->getJson('/api/stats/sends')->assertOk()->json('data');

        $this->assertSame([0, 0, 0, 0, 0, 0, 1], $data['series']['delayed']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 0], $data['series']['accepted']);
        $this->assertSame(2, $data['totals']['sent']);
        $this->assertSame(1, $data['totals']['delayed']);
        $this->assertSame(0.5, $data['totals']['delivery_rate']);
    }

    public function test_range_param_validated(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->assertCount(14, $this->getJson('/api/stats/sends?range=14')->assertOk()->json('data.days'));
        $this->assertCount(30, $this->getJson('/api/stats/sends?range=30')->assertOk()->json('data.days'));
        $this->getJson('/api/stats/sends?range=9')->assertStatus(422);
    }

    public function test_only_own_logs_are_counted(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->makeLog($other, 'delivered', now()->setTime(1, 0));
        Sanctum::actingAs($user);

        $data = $this->getJson('/api/stats/sends')->assertOk()->json('data');

        $this->assertSame(0, $data['totals']['sent']);
    }

    public function test_previous_period_totals_and_boundary(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        // Inside the previous window [start - 7d, start).
        $this->makeLog($user, 'delivered', now()->subDays(8)->setTime(12, 0));
        $this->makeLog($user, 'bounced', now()->subDays(13)->setTime(12, 0));
        // Exactly at the start boundary: counts in the CURRENT window.
        $this->makeLog($user, 'delivered', now()->subDays(6)->startOfDay());
        // Before the previous window entirely: counted nowhere.
        $this->makeLog($user, 'delivered', now()->subDays(20)->setTime(12, 0));

        $data = $this->getJson('/api/stats/sends')->assertOk()->json('data');

        $this->assertSame(2, $data['previous']['sent']);
        $this->assertSame(1, $data['previous']['delivered']);
        $this->assertSame(1, $data['previous']['bounced']);
        $this->assertSame(1, $data['totals']['sent']);
        $this->assertSame(1, $data['series']['delivered'][0]);
    }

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

    public function test_domain_filter_counts_only_that_domain(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $a = $this->domain($user, 'a.test');
        $b = $this->domain($user, 'b.test');
        $foreign = $this->domain($other, 'c.test');
        Sanctum::actingAs($user);

        $this->makeLog($user, 'delivered', now()->setTime(1, 0), ['domain_id' => $a->id]);
        $this->makeLog($user, 'delivered', now()->setTime(2, 0), ['domain_id' => $a->id]);
        $this->makeLog($user, 'bounced', now()->setTime(3, 0), ['domain_id' => $b->id]);
        $this->makeLog($other, 'delivered', now()->setTime(4, 0), ['domain_id' => $foreign->id]);

        $this->assertSame(2, $this->getJson("/api/stats/sends?domain_id={$a->id}")->json('data.totals.sent'));
        $this->assertSame(1, $this->getJson("/api/stats/sends?domain_id={$b->id}")->json('data.totals.bounced'));
        $this->assertSame(3, $this->getJson('/api/stats/sends')->json('data.totals.sent'));
        // Another account's domain is not an oracle - it just matches nothing.
        $this->assertSame(0, $this->getJson("/api/stats/sends?domain_id={$foreign->id}")->json('data.totals.sent'));
    }

    public function test_from_to_window_includes_the_last_day(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $from = now()->subDays(10)->toDateString();
        $to = now()->subDays(5)->toDateString();

        $this->makeLog($user, 'delivered', now()->subDays(10)->startOfDay());
        $this->makeLog($user, 'delivered', now()->subDays(5)->setTime(23, 59));
        $this->makeLog($user, 'delivered', now()->subDays(4)->startOfDay()); // after
        $this->makeLog($user, 'delivered', now()->subDays(11)->setTime(23, 59)); // before -> previous

        $data = $this->getJson("/api/stats/sends?from={$from}&to={$to}")->assertOk()->json('data');

        $this->assertNull($data['range']);
        $this->assertSame($from, $data['from']);
        $this->assertSame($to, $data['to']);
        $this->assertCount(6, $data['days']);
        $this->assertSame(2, $data['totals']['sent']);
        $this->assertSame([1, 0, 0, 0, 0, 1], $data['series']['delivered']);
        // The same-length window right before [from, to].
        $this->assertSame(1, $data['previous']['sent']);
    }

    public function test_all_time_starts_at_the_first_send_and_has_no_previous(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->makeLog($user, 'delivered', now()->subDays(40)->setTime(9, 0));
        $this->makeLog($user, 'accepted', now()->setTime(9, 0));

        $data = $this->getJson('/api/stats/sends?range=all')->assertOk()->json('data');

        $this->assertNull($data['range']);
        $this->assertCount(41, $data['days']);
        $this->assertSame(now()->subDays(40)->toDateString(), $data['days'][0]);
        $this->assertSame(now()->toDateString(), end($data['days']));
        $this->assertSame(2, $data['totals']['sent']);
        $this->assertNull($data['previous']);
    }

    public function test_all_time_with_no_sends_is_just_today(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $data = $this->getJson('/api/stats/sends?range=all')->assertOk()->json('data');

        $this->assertSame([now()->toDateString()], $data['days']);
        $this->assertSame(0, $data['totals']['sent']);
    }

    public function test_window_is_clamped_to_a_year(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $days = $this->getJson('/api/stats/sends?from=2000-01-01')->assertOk()->json('data.days');

        $this->assertCount(366, $days);
        $this->assertSame(now()->toDateString(), end($days));
    }

    public function test_failed_and_rejected_are_one_series_outside_sent_and_rates(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->makeLog($user, 'failed', now()->setTime(1, 0));
        $this->makeLog($user, 'rejected', now()->setTime(2, 0));
        $this->makeLog($user, 'delivered', now()->setTime(3, 0));

        $data = $this->getJson('/api/stats/sends')->assertOk()->json('data');

        $this->assertSame([0, 0, 0, 0, 0, 0, 2], $data['series']['failed']);
        $this->assertSame(2, $data['totals']['failed']);
        $this->assertSame(1, $data['totals']['sent']);
        $this->assertSame(1, $data['totals']['delivery_rate']);
    }

    public function test_sandbox_sends_are_not_counted(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->makeLog($user, 'delivered', now()->setTime(1, 0), ['channel' => 'sandbox']);

        $this->assertSame(0, $this->getJson('/api/stats/sends?range=all')->json('data.totals.sent'));
    }

    public function test_bad_filters_are_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/stats/sends?from=01-01-2026')->assertStatus(422);
        $this->getJson('/api/stats/sends?domain_id=abc')->assertStatus(422);
        $this->getJson('/api/stats/sends?range=forever')->assertStatus(422);
    }
}
