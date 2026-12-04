<?php

namespace App\Services;

use App\Models\Setting;

/**
 * The domain cleanup periods, edited in superadmin > Domain cleanup.
 *
 * Saved settings win; config/domains.php holds the defaults (no env - the
 * operator changes these in the panel, not in a deploy). 0 switches a sweep
 * off.
 *
 *  - unverified_ttl_days: days from add to automatic removal of a domain
 *    that never verified (domains:prune-unverified). Read when a domain is
 *    added, so a change reaches domains added AFTER it; existing deadlines
 *    keep the date the customer was already shown.
 *  - unverified_warning_days: the "verify before {date}" email goes out this
 *    many days before removal.
 *  - suspended_release_days: days of suspension (with no open appeal) before
 *    the account's SES identities are released (domains:release-suspended).
 *    Read live, counted from the suspension date.
 */
class DomainLifecycle
{
    public const KEYS = ['unverified_ttl_days', 'unverified_warning_days', 'suspended_release_days'];

    /** Bounds the panel enforces. */
    public const MAX_DAYS = 90;

    public const MAX_WARNING_DAYS = 30;

    public static function unverifiedTtlDays(): int
    {
        return self::read('unverified_ttl_days', 14);
    }

    public static function unverifiedWarningDays(): int
    {
        return self::read('unverified_warning_days', 3);
    }

    public static function suspendedReleaseDays(): int
    {
        return self::read('suspended_release_days', 7);
    }

    /** @return array{unverified_ttl_days:int, unverified_warning_days:int, suspended_release_days:int} */
    public static function all(): array
    {
        return [
            'unverified_ttl_days' => self::unverifiedTtlDays(),
            'unverified_warning_days' => self::unverifiedWarningDays(),
            'suspended_release_days' => self::suspendedReleaseDays(),
        ];
    }

    /** @return array<string,int> the code defaults (config/domains.php) */
    public static function defaults(): array
    {
        return [
            'unverified_ttl_days' => (int) config('domains.unverified_ttl_days', 14),
            'unverified_warning_days' => (int) config('domains.unverified_warning_days', 3),
            'suspended_release_days' => (int) config('domains.suspended_release_days', 7),
        ];
    }

    public static function set(string $key, ?int $days): void
    {
        Setting::set('domains.'.$key, $days === null ? null : (string) max(0, $days));
    }

    protected static function read(string $key, int $fallback): int
    {
        try {
            $saved = Setting::get('domains.'.$key);
        } catch (\Throwable) {
            // No settings table yet (fresh install mid-migration) - use the default.
            $saved = null;
        }

        if ($saved !== null && is_numeric($saved)) {
            return max(0, (int) $saved);
        }

        return max(0, (int) config('domains.'.$key, $fallback));
    }
}
