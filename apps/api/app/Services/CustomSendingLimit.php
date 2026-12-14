<?php

namespace App\Services;

use App\Exceptions\SendRejected;
use App\Models\QuotaCounter;
use App\Models\User;

/**
 * The customer's own monthly sending cap (Mailgun's "custom sending limit",
 * 2026-12-05). A guard against a leaked key or a runaway loop, set below the
 * plan quota. Reaching it stops transactional sending; the customer
 * re-enables it in the dashboard, which lets sending continue for the rest
 * of the CURRENT billing period. The next period the cap applies again.
 *
 * Because it guards against a leaked key, the API may only tighten it:
 * PUT /v1/account/limit/custom can add a cap or lower the current one, while
 * raising, clearing and re-enabling (PUT .../enable) answer 403
 * custom_limit_dashboard_only (AccountApiController), and a domain-bound key
 * gets 403 key_domain_bound (api.scope:unbound). set() and reenable() trust
 * their caller: the dashboard path is the one that may loosen the cap.
 *
 * Checked before the quota reservation on a plain read: this is a safety
 * cap the customer chose, not the abuse rail, so a burst overshooting it by a
 * few messages is acceptable.
 */
class CustomSendingLimit
{
    /** @throws SendRejected */
    public function check(User $user, int $units): void
    {
        $limit = $user->custom_monthly_limit;
        if ($limit === null) {
            return;
        }

        $key = QuotaCounter::monthKey($user);
        if ($user->custom_limit_reenabled_key === $key) {
            return;
        }

        $used = QuotaCounter::currentMonthCount($user);
        if ($used + max(1, $units) <= $limit) {
            // A new period: last period's "reached" no longer applies.
            if ($user->custom_limit_reached_at !== null) {
                $user->forceFill(['custom_limit_reached_at' => null])->save();
            }

            return;
        }

        if ($user->custom_limit_reached_at === null) {
            $user->forceFill(['custom_limit_reached_at' => now()])->save();
            app(SecurityLog::class)->record('account.custom_limit_reached', $user, ['limit' => $limit, 'used' => $used]);
        }

        throw SendRejected::customLimitReached($limit);
    }

    /** Set or clear (null) the cap. Changing it starts the cap afresh. */
    public function set(User $user, ?int $limit, ?User $actor = null): void
    {
        $user->forceFill([
            'custom_monthly_limit' => $limit,
            'custom_limit_reached_at' => null,
            'custom_limit_reenabled_key' => null,
        ])->save();

        app(SecurityLog::class)->record('account.custom_limit_updated', $user, ['limit' => $limit], $actor);
    }

    /** Let sending continue past the cap for the rest of this period. */
    public function reenable(User $user, ?User $actor = null): void
    {
        $user->forceFill([
            'custom_limit_reached_at' => null,
            'custom_limit_reenabled_key' => QuotaCounter::monthKey($user),
        ])->save();

        app(SecurityLog::class)->record('account.custom_limit_reenabled', $user, ['limit' => $user->custom_monthly_limit], $actor);
    }

    public static function present(User $user): array
    {
        $limit = $user->custom_monthly_limit;
        $key = QuotaCounter::monthKey($user);
        $reenabled = $limit !== null && $user->custom_limit_reenabled_key === $key;
        $used = QuotaCounter::currentMonthCount($user);

        return [
            'limit' => $limit,
            'used' => $used,
            'disabled' => $limit !== null && ! $reenabled && $used >= $limit,
            'reenabled_for_period' => $reenabled,
            'resets_on' => QuotaCounter::monthResetsOn($user)->toDateString(),
        ];
    }
}
