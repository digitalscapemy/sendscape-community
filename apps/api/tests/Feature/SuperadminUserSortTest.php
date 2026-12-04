<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\QuotaCounter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperadminUserSortTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Sanctum::actingAs(User::factory()->superadmin()->create());
    }

    private function account(string $slug, array $attributes = []): User
    {
        $user = User::factory()->create(['email' => "sort-{$slug}@example.com"]);
        $user->forceFill($attributes)->save();

        return $user;
    }

    /** @return list<string> the slugs in the order the API returned them */
    private function order(string $query): array
    {
        return collect($this->getJson("/api/superadmin/users?search=sort-&{$query}")->assertOk()->json('data'))
            ->map(fn ($row) => str($row['email'])->between('sort-', '@')->toString())
            ->all();
    }

    public function test_defaults_to_newest_first_and_ignores_an_unknown_column(): void
    {
        $this->account('old', ['created_at' => now()->subDays(3)]);
        $this->account('new', ['created_at' => now()->subDay()]);

        $this->assertSame(['new', 'old'], $this->order(''));
        $this->assertSame(['new', 'old'], $this->order('sort=password&dir=asc'));
        $this->assertSame(['old', 'new'], $this->order('sort=joined&dir=asc'));
    }

    public function test_sorts_by_name_ignoring_case(): void
    {
        $this->account('b', ['name' => 'BRAVO']);
        $this->account('a', ['name' => 'alpha']);
        $this->account('c', ['name' => 'charlie']);

        $this->assertSame(['a', 'b', 'c'], $this->order('sort=name&dir=asc'));
        $this->assertSame(['c', 'b', 'a'], $this->order('sort=name&dir=desc'));
    }

    public function test_sorts_by_status_and_source(): void
    {
        $this->account('active', ['signup_channel' => 'social']);
        $this->account('paused', ['is_paused' => true, 'signup_channel' => 'direct']);
        $this->account('suspended', ['suspended_at' => now()]);

        $this->assertSame(['suspended', 'paused', 'active'], $this->order('sort=status&dir=desc'));
        $this->assertSame(['suspended', 'paused', 'active'], $this->order('sort=source&dir=asc'));
    }

    public function test_sorts_by_domain_count(): void
    {
        $this->account('none');
        $two = $this->account('two');

        foreach (['one.example.com', 'two.example.com'] as $name) {
            Domain::create(['user_id' => $two->id, 'domain' => $name, 'verification_status' => 'verified']);
        }

        $this->assertSame(['two', 'none'], $this->order('sort=domains&dir=desc'));
    }

    public function test_today_uses_each_accounts_own_day(): void
    {
        Carbon::setTestNow('2026-11-09 12:00:00');

        $east = $this->account('east', ['quota_timezone' => 'Pacific/Kiritimati']);
        $west = $this->account('west', ['quota_timezone' => 'Pacific/Pago_Pago']);
        $default = $this->account('default');

        foreach ([[$east, 5], [$west, 9], [$default, 1]] as [$user, $count]) {
            QuotaCounter::forceCreate([
                'user_id' => $user->id, 'period' => 'day',
                'period_key' => QuotaCounter::dayKey(null, $user), 'count' => $count,
            ]);
        }

        // Yesterday's big count for `default` must not win.
        QuotaCounter::forceCreate([
            'user_id' => $default->id, 'period' => 'day',
            'period_key' => now()->subDay()->format('Y-m-d'), 'count' => 100,
        ]);

        $this->assertSame(['west', 'east', 'default'], $this->order('sort=today&dir=desc'));
        $this->assertSame(['default', 'east', 'west'], $this->order('sort=today&dir=asc'));
    }

    public function test_sort_applies_across_pages(): void
    {
        foreach (range(1, 26) as $i) {
            $this->account(sprintf('%02d', $i), ['name' => sprintf('user %02d', 27 - $i)]);
        }

        // user 26 is account 01, so account 26 (user 01) is last on page 2.
        $this->assertSame('01', $this->order('sort=name&dir=desc&per_page=25&page=1')[0]);
        $this->assertSame(['26'], $this->order('sort=name&dir=desc&per_page=25&page=2'));
    }
}
