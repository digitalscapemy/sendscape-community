<?php

namespace App\Support;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Timestamps in what customers receive - the API's email and suppression
 * objects, webhook payloads, CSV exports - are written in the ACCOUNT's
 * timezone (users.quota_timezone, else timezone), as ISO 8601 with its offset, so a
 * London account reads +00:00/+01:00 and a New York one -05:00/-04:00.
 * The instant is the same either way; only the rendering changes.
 *
 * Storage and every period/quota calculation stay on config('app.timezone')
 * - this is a presentation concern only (see the users.timezone migration).
 *
 * Zones are memoized on a SCOPED instance (forgotten between queue jobs, like
 * PlanCatalog), so a 100-row list costs one lookup, and a long-running
 * worker picks up a changed preference on its next job.
 */
class AccountTime
{
    /** @var array<int, string> user id => timezone */
    protected array $zones = [];

    public static function instance(): self
    {
        $app = app();

        if (! $app->bound(self::class)) {
            $app->scoped(self::class);
        }

        return $app->make(self::class);
    }

    public static function zone(?int $userId): string
    {
        if (! $userId) {
            return 'UTC';
        }

        $memo = &self::instance()->zones;

        if (! isset($memo[$userId])) {
            // quota_timezone is the ACCOUNT's zone (set once at signup from
            // the browser, then operator-only), so it does not move when a
            // teammate changes their display preference; timezone is the
            // fallback for accounts that predate it. Read off the whole row
            // so this works before the quota_timezone column exists.
            $user = User::query()->whereKey($userId)->first();
            $valid = fn ($tz) => is_string($tz) && in_array($tz, Timezones::all(), true);

            // users.timezone defaults to the platform zone, so an untouched
            // value says nothing about the customer; their signup country
            // (from Cloudflare) is the better guess until they set a zone.
            $untouched = ($user?->timezone ?? null) === self::PLATFORM_DEFAULT;
            $fromCountry = self::forCountry($user?->signup_country ?? null);

            $memo[$userId] = match (true) {
                $valid($user?->quota_timezone ?? null) => $user->quota_timezone,
                $untouched && $fromCountry !== null => $fromCountry,
                $valid($user?->timezone ?? null) => $user->timezone,
                default => 'UTC',
            };
        }

        return $memo[$userId];
    }

    /** ISO 8601 in the account's timezone, or null. */
    public static function iso(?CarbonInterface $at, ?int $userId): ?string
    {
        return $at ? Carbon::instance($at)->setTimezone(self::zone($userId))->toIso8601String() : null;
    }

    /** The users.timezone column default - not a choice anyone made. */
    public const PLATFORM_DEFAULT = 'Asia/Kuala_Lumpur';

    /**
     * Countries spanning several zones, mapped to their most populous one.
     * PHP lists a country's zones alphabetically, which would make the US
     * America/Adak and Portugal Atlantic/Azores.
     */
    protected const PRIMARY_ZONES = [
        'US' => 'America/New_York', 'CA' => 'America/Toronto', 'MX' => 'America/Mexico_City',
        'BR' => 'America/Sao_Paulo', 'AR' => 'America/Argentina/Buenos_Aires', 'CL' => 'America/Santiago',
        'AU' => 'Australia/Sydney', 'NZ' => 'Pacific/Auckland', 'RU' => 'Europe/Moscow',
        'ID' => 'Asia/Jakarta', 'CN' => 'Asia/Shanghai', 'KZ' => 'Asia/Almaty', 'MN' => 'Asia/Ulaanbaatar',
        'ES' => 'Europe/Madrid', 'PT' => 'Europe/Lisbon', 'DE' => 'Europe/Berlin', 'GB' => 'Europe/London',
        'UA' => 'Europe/Kyiv', 'EC' => 'America/Guayaquil', 'CD' => 'Africa/Kinshasa', 'MY' => 'Asia/Kuala_Lumpur',
    ];

    /** A sensible zone for an ISO country code, or null. */
    public static function forCountry(?string $country): ?string
    {
        $cc = strtoupper((string) $country);
        if (! preg_match('/^[A-Z]{2}$/', $cc)) {
            return null;
        }

        if (isset(self::PRIMARY_ZONES[$cc])) {
            return self::PRIMARY_ZONES[$cc];
        }

        try {
            return \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, $cc)[0] ?? null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Drop a memoized zone after the owner changes their preference. */
    public static function forget(int $userId): void
    {
        unset(self::instance()->zones[$userId]);
    }
}
