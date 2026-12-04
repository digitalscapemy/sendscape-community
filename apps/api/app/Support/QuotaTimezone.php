<?php

namespace App\Support;

use App\Models\QuotaCounter;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Writes users.quota_timezone - the zone the DAILY quota resets in - and
 * users.country, which the customer confirms with it (the dashboard popup
 * asks for the country first; the zone follows from it).
 *
 * Self-service exactly once (signup, or the dashboard's required popup for
 * accounts that predate it); after that only an operator can move it. Every
 * write carries today's daily count onto the new zone's day key, so changing
 * zones can never hand out a fresh day of quota: "today" in the new zone
 * starts at whatever was already used today.
 */
class QuotaTimezone
{
    /** A zone id the picker offers, or null. Never throws - signup must not fail on it. */
    public static function normalize(mixed $value): ?string
    {
        return is_string($value) && in_array($value, Timezones::all(), true) ? $value : null;
    }

    /**
     * `$country` defaults to the zone's own country (signup, operator moves);
     * the popup passes the one the customer confirmed.
     */
    public static function assign(User $user, string $zone, ?string $country = null): void
    {
        $country ??= Timezones::countryOf($zone);

        DB::transaction(function () use ($user, $zone, $country) {
            $fromKey = QuotaCounter::dayKey(null, $user);
            $used = QuotaCounter::currentDayCount($user);

            $user->forceFill(['quota_timezone' => $zone, 'country' => $country])->save();

            $toKey = QuotaCounter::dayKey(null, $user);
            if ($used === 0 || $toKey === $fromKey) {
                return;
            }

            QuotaCounter::insertOrIgnore([
                'user_id' => $user->id, 'period' => 'day', 'period_key' => $toKey,
                'count' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
            QuotaCounter::where('user_id', $user->id)->where('period', 'day')->where('period_key', $toKey)
                ->where('count', '<', $used)
                ->update(['count' => $used, 'updated_at' => now()]);
        });

        // API/webhook/CSV timestamps render in this zone too, memoized per
        // request/job - drop the stale one.
        AccountTime::forget($user->id);
    }
}
