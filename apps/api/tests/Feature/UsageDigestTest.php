<?php

namespace Tests\Feature;

use App\Mail\UsageDigest;
use App\Models\SendLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class UsageDigestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function log(User $user, string $status, Carbon $at): void
    {
        $log = SendLog::create([
            'user_id' => $user->id,
            'from_address' => 'hi@example.com',
            'to_address' => 'dest@example.com',
            'subject' => 'Hi',
            'channel' => 'api',
            'status' => $status,
        ]);
        $log->forceFill(['created_at' => $at])->save();
    }

    /**
     * A user anchored on the 15th: the period that closed on the 15th runs
     * from the 15th of the previous month.
     */
    private function anchoredUser(int $day = 15): User
    {
        $user = User::factory()->create();
        $user->forceFill(['billing_anchor_at' => Carbon::create(2026, 1, $day, 9)])->save();

        return $user->fresh();
    }

    public function test_it_sends_a_digest_for_the_period_that_just_closed(): void
    {
        $this->travelTo(Carbon::create(2026, 3, 15, 7));

        $user = $this->anchoredUser();

        // Inside the closed period (15 Feb - 14 Mar).
        $this->log($user, 'delivered', Carbon::create(2026, 2, 20));
        $this->log($user, 'delivered', Carbon::create(2026, 3, 1));
        $this->log($user, 'bounced', Carbon::create(2026, 3, 2));

        $this->artisan('platform:usage-digest')->assertSuccessful();

        Mail::assertQueued(UsageDigest::class, 1);
        Mail::assertQueued(UsageDigest::class, function ($m) {
            return $m->stats['sent'] === 3
                && $m->stats['delivered'] === 2
                && $m->stats['bounced'] === 1
                && $m->periodStart->toDateString() === '2026-02-15';
        });
    }

    public function test_running_twice_in_a_day_sends_once(): void
    {
        $this->travelTo(Carbon::create(2026, 3, 15, 7));

        $user = $this->anchoredUser();
        $this->log($user, 'delivered', Carbon::create(2026, 3, 1));

        $this->artisan('platform:usage-digest')->assertSuccessful();
        $this->artisan('platform:usage-digest')->assertSuccessful();

        Mail::assertQueued(UsageDigest::class, 1);
    }

    /**
     * The regression that stops someone "simplifying" this into a
     * first-of-the-month cron: the period is the billing anniversary, so the
     * digest for a 15th-anchored user must not fire on the 1st.
     */
    public function test_the_period_follows_the_billing_anchor_not_the_calendar(): void
    {
        $user = $this->anchoredUser();

        // Sends inside the period running 15 Feb - 14 Mar.
        $this->travelTo(Carbon::create(2026, 3, 5, 7));
        $this->log($user, 'delivered', Carbon::create(2026, 3, 1));

        // The 1st of the month is NOT this user's rollover. Their period is
        // still open, and the previous one (15 Jan - 14 Feb) had no sends, so
        // a calendar-month implementation would mail here and this must not.
        $this->travelTo(Carbon::create(2026, 3, 1, 7));
        $this->artisan('platform:usage-digest')->assertSuccessful();

        Mail::assertNothingQueued();

        // On their actual anniversary the period closes and the digest lands,
        // reporting the anchored window rather than a calendar month.
        $this->travelTo(Carbon::create(2026, 3, 15, 7));
        $this->artisan('platform:usage-digest')->assertSuccessful();

        Mail::assertQueued(
            UsageDigest::class,
            fn ($m) => $m->periodStart->toDateString() === '2026-02-15'
                && $m->periodEnd->toDateString() === '2026-03-15'
        );
    }

    public function test_a_period_with_no_sends_is_not_emailed(): void
    {
        $this->travelTo(Carbon::create(2026, 3, 15, 7));

        $this->anchoredUser();

        $this->artisan('platform:usage-digest')->assertSuccessful();

        Mail::assertNothingQueued();
    }

    public function test_the_digest_preference_is_respected(): void
    {
        $this->travelTo(Carbon::create(2026, 3, 15, 7));

        $user = $this->anchoredUser();
        $user->forceFill(['notify_usage_digest' => false])->save();
        $this->log($user, 'delivered', Carbon::create(2026, 3, 1));

        $this->artisan('platform:usage-digest')->assertSuccessful();

        Mail::assertNothingQueued();
    }

    public function test_a_purged_tombstone_gets_nothing(): void
    {
        $this->travelTo(Carbon::create(2026, 3, 15, 7));

        $user = $this->anchoredUser();
        $this->log($user, 'delivered', Carbon::create(2026, 3, 1));
        $user->forceFill(['purged_at' => now()])->save();

        $this->artisan('platform:usage-digest')->assertSuccessful();

        Mail::assertNothingQueued();
    }

    /**
     * Rejected and failed rows are not sends. Counting them would dilute every
     * rate in the email, and would disagree with the kill switch's own maths.
     */
    public function test_rejected_and_failed_rows_stay_out_of_the_rates(): void
    {
        $this->travelTo(Carbon::create(2026, 3, 15, 7));

        $user = $this->anchoredUser();
        $this->log($user, 'delivered', Carbon::create(2026, 3, 1));
        $this->log($user, 'rejected', Carbon::create(2026, 3, 2));
        $this->log($user, 'failed', Carbon::create(2026, 3, 3));

        $this->artisan('platform:usage-digest')->assertSuccessful();

        Mail::assertQueued(UsageDigest::class, function ($m) {
            return $m->stats['sent'] === 1 && $m->stats['delivery_rate'] === 1.0;
        });
    }

    public function test_sends_outside_the_closed_period_are_excluded(): void
    {
        $this->travelTo(Carbon::create(2026, 3, 15, 7));

        $user = $this->anchoredUser();
        $this->log($user, 'delivered', Carbon::create(2026, 3, 1));   // in period
        $this->log($user, 'delivered', Carbon::create(2026, 1, 20));  // period before
        $this->log($user, 'delivered', Carbon::create(2026, 3, 15, 8)); // new period

        $this->artisan('platform:usage-digest')->assertSuccessful();

        Mail::assertQueued(UsageDigest::class, fn ($m) => $m->stats['sent'] === 1);
    }
}
