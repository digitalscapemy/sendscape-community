<?php

namespace Tests\Feature;

use App\Exceptions\SendRejected;
use App\Models\QuotaCounter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * H4 - the quota check must increment-then-check atomically so a burst of
 * concurrent sends can't all pass on the same stale read and blow past the cap.
 */
class QuotaReserveTest extends TestCase
{
    use RefreshDatabase;

    public function test_reserve_increments_and_then_rejects_at_the_cap(): void
    {
        $user = User::factory()->create(['daily_limit' => 2, 'monthly_limit' => 100]);

        QuotaCounter::reserve($user, 2, 100);
        QuotaCounter::reserve($user, 2, 100);
        $this->assertSame(2, QuotaCounter::currentDayCount($user));

        $this->expectException(SendRejected::class);
        QuotaCounter::reserve($user, 2, 100);
    }

    public function test_reserve_rolls_back_the_day_increment_when_the_month_cap_is_hit(): void
    {
        // Month cap of 1: the first reserve fills it. The second must fail the
        // month check AND roll back the day increment it already applied, or a
        // rejected send would still consume daily quota.
        $user = User::factory()->create(['daily_limit' => 100, 'monthly_limit' => 1]);

        QuotaCounter::reserve($user, 100, 1);
        $this->assertSame(1, QuotaCounter::currentDayCount($user));

        try {
            QuotaCounter::reserve($user, 100, 1);
            $this->fail('expected SendRejected for the monthly cap');
        } catch (SendRejected) {
            // expected
        }

        $this->assertSame(1, QuotaCounter::currentDayCount($user), 'day increment was not rolled back');
        $this->assertSame(1, QuotaCounter::currentMonthCount($user));
    }

    public function test_release_refunds_the_day_that_was_charged_not_today(): void
    {
        $user = User::factory()->create();
        $this->travelTo(now()->setTimezone($user->quotaTimezone())->setTime(23, 59, 59));
        $reservedAt = now();

        QuotaCounter::reserve($user, 10, 100);
        $this->travel(2)->seconds(); // the send fails after midnight
        QuotaCounter::reserve($user, 10, 100); // a new-day send

        QuotaCounter::release($user, 1, $reservedAt);

        $this->assertSame(1, QuotaCounter::currentDayCount($user), 'today keeps its own send');
        $this->assertSame(0, (int) QuotaCounter::where('user_id', $user->id)->where('period', 'day')
            ->where('period_key', QuotaCounter::dayKey($reservedAt, $user))->value('count'));
    }

    public function test_release_hands_a_reservation_back(): void
    {
        $user = User::factory()->create();

        QuotaCounter::reserve($user, 10, 100);
        $this->assertSame(1, QuotaCounter::currentDayCount($user));

        QuotaCounter::release($user);
        $this->assertSame(0, QuotaCounter::currentDayCount($user));
        $this->assertSame(0, QuotaCounter::currentMonthCount($user));
    }

    public function test_multi_recipient_reserve_is_refused_whole_when_it_does_not_fit(): void
    {
        $user = User::factory()->create();

        QuotaCounter::reserve($user, 5, 100, 3);

        try {
            QuotaCounter::reserve($user, 5, 100, 3); // 3 + 3 > 5
            $this->fail('expected SendRejected for the daily cap');
        } catch (SendRejected) {
            // expected
        }

        $this->assertSame(3, QuotaCounter::currentDayCount($user), 'a refused send charges nothing');
        QuotaCounter::reserve($user, 5, 100, 2); // exactly fills the cap
        $this->assertSame(5, QuotaCounter::currentDayCount($user));
    }

    public function test_purchased_extra_blocks_raise_the_monthly_ceiling_without_overage_opt_in(): void
    {
        $user = User::factory()->create();
        QuotaCounter::insert([
            'user_id' => $user->id, 'period' => 'month_extra', 'period_key' => QuotaCounter::monthKey($user),
            'count' => 1000, 'created_at' => now(), 'updated_at' => now(),
        ]);

        QuotaCounter::reserve($user, 5000, 1, 2); // limit 1 + 1000 extra

        $this->assertSame(2, QuotaCounter::currentMonthCount($user));
    }
}
