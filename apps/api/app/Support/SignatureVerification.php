<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Decides whether an inbound webhook must have its signature checked.
 *
 * The `*_VERIFY_SIGNATURE` env toggles exist for local development and the
 * test suite. In production they are IGNORED: a stray `=false` there would
 * let anyone forge SES bounces (suppressing addresses, tripping the kill
 * switch). Verification is
 * forced on and the misconfiguration is logged loudly instead.
 */
final class SignatureVerification
{
    /** @var array<string, bool> config keys already reported in this process */
    private static array $reported = [];

    public static function required(string $configKey, string $envName): bool
    {
        if ((bool) config($configKey, true)) {
            return true;
        }

        if (! app()->isProduction()) {
            return false;
        }

        // Once per worker process, so a flood of webhooks cannot flood the
        // alert channel too.
        if (! isset(self::$reported[$configKey])) {
            self::$reported[$configKey] = true;
            Log::error("{$envName}=false is ignored in production; signature verification stays on.");
        }

        return true;
    }

    /** @internal for tests */
    public static function resetReported(): void
    {
        self::$reported = [];
    }
}
