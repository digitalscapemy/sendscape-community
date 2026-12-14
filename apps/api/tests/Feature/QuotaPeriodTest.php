<?php

namespace Tests\Feature;

use App\Models\QuotaCounter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The monthly quota period is anchored to the user's billing anniversary
 * (signup date until a paid plan sets billing_anchor_at), not the calendar month.
 */
class QuotaPeriodTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function userAnchoredOn(string $date): User
    {
        $user = User::factory()->create();
        $user->forceFill(['created_at' => Carbon::parse($date)])->saveQuietly();

        return $user->fresh();
    }

    public function test_period_runs_from_anchor_day_to_day_before_next(): void
    {
        $user = $this->userAnchoredOn('2026-01-15');

        // Before the anchor day: still in the period that started last month.
        $this->assertSame('2026-06-15', QuotaCounter::monthKey($user, Carbon::parse('2026-07-04')));

        // On and after the anchor day: new period.
        $this->assertSame('2026-07-15', QuotaCounter::monthKey($user, Carbon::parse('2026-07-15')));
        $this->assertSame('2026-07-15', QuotaCounter::monthKey($user, Carbon::parse('2026-08-14')));
        $this->assertSame('2026-08-15', QuotaCounter::monthKey($user, Carbon::parse('2026-08-15')));
    }

    public function test_anchor_day_clamps_in_short_months(): void
    {
        $user = $this->userAnchoredOn('2026-01-31');

        // February has no 31st: the period starts on Feb 28 (non-leap 2026).
        $this->assertSame('2026-01-31', QuotaCounter::monthKey($user, Carbon::parse('2026-02-27')));
        $this->assertSame('2026-02-28', QuotaCounter::monthKey($user, Carbon::parse('2026-02-28')));
        $this->assertSame('2026-02-28', QuotaCounter::monthKey($user, Carbon::parse('2026-03-30')));
        $this->assertSame('2026-03-31', QuotaCounter::monthKey($user, Carbon::parse('2026-03-31')));
    }

    public function test_explicit_billing_anchor_overrides_signup_date(): void
    {
        $user = $this->userAnchoredOn('2026-01-15');
        // billing_anchor_at is operator/system-set (plan activation), not mass-assignable.
        $user->forceFill(['billing_anchor_at' => Carbon::parse('2026-07-02')])->save();
        $user = $user->fresh();

        $this->assertSame('2026-07-02', QuotaCounter::monthKey($user, Carbon::parse('2026-07-20')));
        $this->assertSame('2026-08-02', QuotaCounter::monthKey($user, Carbon::parse('2026-08-02')));
    }

    public function test_month_resets_on_next_anchor_day(): void
    {
        $user = $this->userAnchoredOn('2026-01-31');

        $this->assertSame('2026-02-28', QuotaCounter::monthResetsOn($user, Carbon::parse('2026-02-10'))->toDateString());
        $this->assertSame('2026-03-31', QuotaCounter::monthResetsOn($user, Carbon::parse('2026-03-01'))->toDateString());
    }

    public function test_counter_resets_when_period_rolls_over(): void
    {
        $user = $this->userAnchoredOn('2026-01-15');

        Carbon::setTestNow('2026-07-10');
        QuotaCounter::incrementFor($user);
        QuotaCounter::incrementFor($user);
        $this->assertSame(2, QuotaCounter::currentMonthCount($user));

        // Day before the anchor: same period, still 2.
        Carbon::setTestNow('2026-07-14');
        $this->assertSame(2, QuotaCounter::currentMonthCount($user));

        // Anchor day: new period, counter is fresh.
        Carbon::setTestNow('2026-07-15');
        $this->assertSame(0, QuotaCounter::currentMonthCount($user));
        QuotaCounter::incrementFor($user);
        $this->assertSame(1, QuotaCounter::currentMonthCount($user));
    }
}
