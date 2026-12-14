<?php

namespace Tests\Feature;

use App\Models\QuotaCounter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The free-tier marketing cap is reserved with one conditional increment, so
 * no interleaving of workers can take more units than the cap.
 */
class MarketingQuotaReserveTest extends TestCase
{
    use RefreshDatabase;

    public function test_reserve_stops_exactly_at_the_cap(): void
    {
        $user = User::factory()->create();

        $this->assertNotNull(QuotaCounter::reserveMarketingFor($user, 2));
        $this->assertNotNull(QuotaCounter::reserveMarketingFor($user, 2));
        $this->assertNull(QuotaCounter::reserveMarketingFor($user, 2));
        $this->assertSame(2, QuotaCounter::currentMarketingMonthCount($user));
    }

    public function test_release_returns_a_unit_to_the_month_it_came_from_and_floors_at_zero(): void
    {
        $user = User::factory()->create();

        $key = QuotaCounter::reserveMarketingFor($user, 1);
        $this->assertSame(QuotaCounter::marketingMonthKey(), $key);
        QuotaCounter::releaseMarketingFor($user, $key);
        QuotaCounter::releaseMarketingFor($user, $key);

        $this->assertSame(0, QuotaCounter::currentMarketingMonthCount($user));
        $this->assertNotNull(QuotaCounter::reserveMarketingFor($user, 1));
    }

    public function test_a_unit_reserved_last_month_is_released_to_last_month(): void
    {
        $user = User::factory()->create();
        $this->travelTo(now()->startOfMonth()->subMinute());
        $key = QuotaCounter::reserveMarketingFor($user, 5);
        $this->travelBack();
        $this->travelTo(now()->startOfMonth()->addMinute());
        QuotaCounter::reserveMarketingFor($user, 5);

        QuotaCounter::releaseMarketingFor($user, $key);

        $this->assertSame(1, QuotaCounter::currentMarketingMonthCount($user));
    }
}
