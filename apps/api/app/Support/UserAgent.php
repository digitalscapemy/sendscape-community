<?php

namespace App\Support;

/**
 * A human label for a User-Agent string.
 *
 * Ordered string checks rather than a package: this is cosmetic text on a
 * security email and a session list, and it is not worth a dependency that
 * ships its own regex database on its own release cadence. The raw UA is kept
 * alongside wherever this is displayed, for support.
 */
class UserAgent
{
    public static function label(?string $ua): string
    {
        $ua = trim((string) $ua);

        if ($ua === '') {
            return 'Unknown device';
        }

        $browser = match (true) {
            // Order matters: Edge and Opera both claim Chrome, and Chrome
            // claims Safari.
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => null,
        };

        $platform = match (true) {
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'iPad') => 'iPad',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => null,
        };

        return match (true) {
            $browser && $platform => "{$browser} on {$platform}",
            (bool) $browser => $browser,
            (bool) $platform => $platform,
            default => 'Unknown device',
        };
    }
}
