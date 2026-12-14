<?php

namespace App\Models;

use App\Contracts\QuotaPolicy;
use App\Exceptions\SendRejected;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class QuotaCounter extends Model
{
    protected $fillable = [
        'user_id', 'period', 'period_key', 'count',
    ];

    /**
     * The daily counter key: the calendar date at `$at` in the user's locked
     * quota timezone (midnight there is when the daily limit refills). No
     * user = the app timezone, for platform-wide "today" figures.
     */
    public static function dayKey(?Carbon $at = null, ?User $user = null): string
    {
        $at = ($at ?? now())->copy();

        return ($user ? $at->setTimezone($user->quotaTimezone()) : $at)->format('Y-m-d');
    }

    /**
     * The monthly period is anchored to the user's billing anniversary, not
     * the calendar month: a user anchored on the 15th runs 15th → 14th. The
     * key is the period's start date, so rollover is automatic (a new key
     * simply starts counting from zero). Anchor days past a month's end clamp
     * to its last day (31st → Feb 28).
     */
    public static function monthKey(User $user, ?Carbon $at = null): string
    {
        return static::currentPeriodStart($user, $at)->format('Y-m-d');
    }

    /**
     * When the current monthly period ends and the quota refills - the next
     * anchor day.
     */
    public static function monthResetsOn(User $user, ?Carbon $at = null): Carbon
    {
        $anchorDay = $user->billingAnchor()->day;
        $next = static::currentPeriodStart($user, $at)->startOfMonth()->addMonth();

        return $next->day(min($anchorDay, $next->daysInMonth));
    }

    protected static function currentPeriodStart(User $user, ?Carbon $at = null): Carbon
    {
        $at = ($at ?? now())->copy()->startOfDay();
        $anchorDay = $user->billingAnchor()->day;

        $start = $at->copy()->day(min($anchorDay, $at->daysInMonth));

        if ($start->greaterThan($at)) {
            $prev = $at->copy()->startOfMonth()->subMonth();
            $start = $prev->day(min($anchorDay, $prev->daysInMonth));
        }

        return $start;
    }

    public static function currentDayCount(User $user): int
    {
        return (int) static::where('user_id', $user->id)
            ->where('period', 'day')->where('period_key', static::dayKey(null, $user))
            ->value('count');
    }

    public static function currentMonthCount(User $user): int
    {
        return (int) static::where('user_id', $user->id)
            ->where('period', 'month')->where('period_key', static::monthKey($user))
            ->value('count');
    }

    /**
     * Atomically increment both the day and month counters for a user.
     */
    public static function incrementFor(User $user): void
    {
        foreach ([['day', static::dayKey(null, $user)], ['month', static::monthKey($user)]] as [$period, $key]) {
            static::ensureRow($user->id, $period, $key);
            static::counter($user->id, $period, $key)->update(['count' => DB::raw('count + 1')]);
        }
    }

    /**
     * Make sure the counter row exists - insertOrIgnore, never firstOrCreate.
     *
     * Two first-sends-of-the-day race the insert. firstOrCreate's SELECT then
     * INSERT lets the loser hit the unique index, and on Postgres a unique
     * violation inside the enclosing transaction poisons the whole
     * transaction (the same hazard CommissionAccrual defends against). The
     * SQLite test suite cannot reproduce that, so the shape here has to be
     * right by construction.
     */
    protected static function ensureRow(int $userId, string $period, string $key): void
    {
        static::insertOrIgnore([
            'user_id' => $userId,
            'period' => $period,
            'period_key' => $key,
            'count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** The query for one counter row. */
    protected static function counter(int $userId, string $period, string $key): Builder
    {
        return static::where('user_id', $userId)->where('period', $period)->where('period_key', $key);
    }

    /**
     * The most extra-email allowance pay-as-you-go may buy in one period:
     * overage_cap_percent of the monthly limit (Resend: default 400%, i.e. up
     * to 5x the quota in all). Once reached, sending stops until the period
     * resets, exactly like a monthly refusal.
     */
    public static function overageCeiling(User $user, int $monthlyLimit): int
    {
        $pct = (int) ($user->overage_cap_percent ?: config('sending.overage_cap.default', 400));

        // Extra emails are sold in whole blocks, so the cap is whole blocks
        // too - rounded up, and never less than one block per 100%.
        $blocks = max(intdiv($pct, 100), (int) ceil($monthlyLimit * $pct / 100 / self::OVERAGE_BLOCK_EMAILS));

        return $blocks * self::OVERAGE_BLOCK_EMAILS;
    }

    /** "Extra emails" are sold in blocks of this many sends. */
    public const OVERAGE_BLOCK_EMAILS = 1000;

    /**
     * Extra monthly allowance purchased this period (overage blocks), keyed
     * like the month counter under period 'month_extra'.
     */
    public static function currentMonthExtra(User $user): int
    {
        return (int) static::where('user_id', $user->id)
            ->where('period', 'month_extra')->where('period_key', static::monthKey($user))
            ->value('count');
    }

    /**
     * Reserve a send against both the daily and monthly caps atomically.
     *
     * `$units` is the number of RECIPIENTS (to + cc + bcc, or the SMTP
     * envelope): quota counts recipients, not messages - the way SES meters
     * the shared account and the way Resend counts its quota. A message that
     * does not fit in what is left is refused whole, never partly sent.
     *
     * The counter is incremented and re-checked under a row lock inside a
     * transaction, so the check and the increment are a single step - a burst
     * of concurrent requests can no longer all pass on the same stale read and
     * blow past the cap (the primary abuse rail protecting the shared SES
     * account). Throws on a breached cap and rolls back; if the downstream send
     * then fails, call release() to hand the reservation back.
     *
     * MONTHLY only: when the QuotaPolicy sells this account extra-email
     * blocks (Cloud: opted into overage, paid from prepaid credits), hitting
     * the ceiling buys a 1,000-email block instead of rejecting. The DAILY
     * cap is a reputation rail and is never extended.
     *
     * @throws SendRejected
     */
    public static function reserve(User $user, int $dailyLimit, int $monthlyLimit, int $units = 1): void
    {
        $units = max(1, $units);
        $policy = app(QuotaPolicy::class);
        $overagePriceCents = $policy->overageBlockPrice($user);
        $overagePossible = $overagePriceCents !== null;

        if (! $overagePossible) {
            static::reserveWithoutOverage($user, $dailyLimit, $monthlyLimit, $units);

            return;
        }

        DB::transaction(function () use ($user, $dailyLimit, $monthlyLimit, $units, $overagePossible, $overagePriceCents, $policy) {
            // Lock order is always user -> counters (a balance debit's order),
            // so the user row is locked up front whenever a block purchase
            // might happen inside this transaction.
            $lockedUser = $overagePossible
                ? User::whereKey($user->id)->lockForUpdate()->first()
                : null;

            // Daily: hard, never extended.
            static::checkAndIncrement($user, 'day', static::dayKey(null, $user), $dailyLimit, 'daily', $units);

            // Monthly: effective ceiling includes purchased overage blocks.
            $monthKey = static::monthKey($user);
            static::ensureRow($user->id, 'month', $monthKey);

            $current = (int) static::where('user_id', $user->id)
                ->where('period', 'month')->where('period_key', $monthKey)
                ->lockForUpdate()
                ->value('count');

            $extra = static::currentMonthExtra($user);
            $short = $current + $units - ($monthlyLimit + $extra);

            if ($short > 0) {
                // As many blocks as this message needs. A purchase that fails
                // part-way throws, and the transaction rolls back the blocks
                // already bought - all or nothing.
                $blocks = (int) ceil($short / self::OVERAGE_BLOCK_EMAILS);

                // The overage cap: never buy past overage_cap_percent of the
                // monthly limit. Over it the send is refused like any other
                // monthly refusal and sending waits for the next period.
                if ($extra + $blocks * self::OVERAGE_BLOCK_EMAILS > static::overageCeiling($lockedUser ?? $user, $monthlyLimit)) {
                    throw SendRejected::overageCapReached();
                }

                for ($i = 0; $i < $blocks; $i++) {
                    $purchased = $lockedUser !== null
                        && static::purchaseOverageBlock($policy, $lockedUser, $overagePriceCents, $monthKey);

                    if (! $purchased) {
                        throw SendRejected::quotaExceeded('monthly');
                    }
                }
            }

            static::where('user_id', $user->id)
                ->where('period', 'month')->where('period_key', $monthKey)
                ->update(['count' => DB::raw('count + '.$units)]);
        });
    }

    /**
     * The hot path (no overage block can be bought): each cap is ONE
     * conditional UPDATE - `count = count + N WHERE count + N <= limit` - so
     * the check and the increment are still a single atomic step, but the row
     * lock lasts one statement instead of a whole transaction. Holding it
     * across ~7 round trips capped every account at ~35 sends/second however
     * many connections it opened (burst test 2026-12-03). Zero rows updated =
     * the cap is full. A monthly refusal hands the daily units straight back,
     * the same outcome as the transaction's rollback.
     *
     * @throws SendRejected
     */
    protected static function reserveWithoutOverage(User $user, int $dailyLimit, int $monthlyLimit, int $units): void
    {
        $dayKey = static::dayKey(null, $user);
        $monthKey = static::monthKey($user);
        static::ensureRow($user->id, 'day', $dayKey);
        static::ensureRow($user->id, 'month', $monthKey);

        $increment = ['count' => DB::raw('count + '.$units)];

        if (! static::counter($user->id, 'day', $dayKey)->where('count', '<=', $dailyLimit - $units)->update($increment)) {
            throw SendRejected::quotaExceeded('daily');
        }

        // Purchased blocks only ever grow within a month, so reading them
        // outside a lock can only be conservative.
        $ceiling = $monthlyLimit + static::currentMonthExtra($user);

        if (! static::counter($user->id, 'month', $monthKey)->where('count', '<=', $ceiling - $units)->update($increment)) {
            static::counter($user->id, 'day', $dayKey)->update(['count' => DB::raw('count - '.$units)]);

            throw SendRejected::quotaExceeded('monthly');
        }
    }

    protected static function checkAndIncrement(User $user, string $period, string $key, int $limit, string $label, int $units = 1): void
    {
        static::ensureRow($user->id, $period, $key);

        $current = (int) static::where('user_id', $user->id)
            ->where('period', $period)->where('period_key', $key)
            ->lockForUpdate()
            ->value('count');

        if ($current + $units > $limit) {
            throw SendRejected::quotaExceeded($label);
        }

        static::where('user_id', $user->id)
            ->where('period', $period)->where('period_key', $key)
            ->update(['count' => DB::raw('count + '.$units)]);
    }

    /**
     * Pay for one extra-email block through the QuotaPolicy and raise this
     * month's extra allowance. Runs on the ALREADY-LOCKED user row inside
     * reserve()'s transaction. Returns false when it cannot be paid for.
     */
    protected static function purchaseOverageBlock(QuotaPolicy $policy, User $lockedUser, int $priceCents, string $monthKey): bool
    {
        if (! $policy->chargeOverageBlock($lockedUser, $priceCents, self::OVERAGE_BLOCK_EMAILS)) {
            return false;
        }

        static::ensureRow($lockedUser->id, 'month_extra', $monthKey);
        static::counter($lockedUser->id, 'month_extra', $monthKey)
            ->update(['count' => DB::raw('count + '.self::OVERAGE_BLOCK_EMAILS)]);

        return true;
    }

    /**
     * Marketing (broadcast) sends are counted separately from the
     * transactional day/month quotas - only the free marketing tier is
     * capped, and by CALENDAR month (marketing has no billing anchor).
     */
    public static function marketingMonthKey(?Carbon $at = null): string
    {
        return ($at ?? now())->format('Y-m');
    }

    public static function currentMarketingMonthCount(User $user): int
    {
        return (int) static::where('user_id', $user->id)
            ->where('period', 'mkt_month')->where('period_key', static::marketingMonthKey())
            ->value('count');
    }

    public static function incrementMarketingFor(User $user): void
    {
        $key = static::marketingMonthKey();
        static::ensureRow($user->id, 'mkt_month', $key);
        static::counter($user->id, 'mkt_month', $key)->update(['count' => DB::raw('count + 1')]);
    }

    /**
     * Take one unit of the free-tier marketing cap BEFORE the send. One
     * conditional UPDATE (`count < cap`), so two workers on the same account
     * can never both take the last unit - a read-then-increment could.
     * Returns the month key charged (hand it back to releaseMarketingFor()
     * if the send does not go out), or null when the cap is reached.
     */
    public static function reserveMarketingFor(User $user, int $cap): ?string
    {
        $key = static::marketingMonthKey();
        static::ensureRow($user->id, 'mkt_month', $key);

        $taken = static::counter($user->id, 'mkt_month', $key)
            ->where('count', '<', $cap)
            ->update(['count' => DB::raw('count + 1')]);

        return $taken > 0 ? $key : null;
    }

    /** Return a unit taken by reserveMarketingFor() to the month it came from. */
    public static function releaseMarketingFor(User $user, string $key): void
    {
        static::counter($user->id, 'mkt_month', $key)
            ->where('count', '>', 0)
            ->update(['count' => DB::raw('count - 1')]);
    }

    /**
     * Return a reservation taken by reserve() when the send ultimately failed.
     *
     * $reservedAt is when reserve() ran. The refund must go back to the day
     * and month that were CHARGED: a send reserved at 23:59:59 that fails
     * after midnight (or one deferred for hours) would otherwise hand a free
     * unit to the new day and leave yesterday's count inflated.
     */
    public static function release(User $user, int $units = 1, ?Carbon $reservedAt = null): void
    {
        $units = max(1, $units);
        $at = $reservedAt ?? now();

        foreach ([['day', static::dayKey($at, $user)], ['month', static::monthKey($user, $at)]] as [$period, $key]) {
            // Floor at zero without GREATEST()/MAX() (they differ between
            // SQLite and Postgres). Zero the short rows FIRST: the other order
            // would decrement a row and then zero it.
            static::counter($user->id, $period, $key)
                ->where('count', '<', $units)
                ->update(['count' => 0]);
            static::counter($user->id, $period, $key)
                ->where('count', '>=', $units)
                ->update(['count' => DB::raw('count - '.$units)]);
        }
    }
}
