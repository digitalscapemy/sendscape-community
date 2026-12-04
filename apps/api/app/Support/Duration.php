<?php

namespace App\Support;

/**
 * Natural-language durations for automation delay / wait steps: "30 minutes",
 * "1 hour", "3 days", "2 weeks". One number, one unit - deliberately not a
 * free-form parser, so what the canvas shows is exactly what runs.
 */
final class Duration
{
    /** Automations never park a contact for longer than this. */
    public const MAX_SECONDS = 30 * 86400;

    public const MIN_SECONDS = 60;

    private const UNITS = [
        'minute' => 60, 'minutes' => 60, 'min' => 60, 'mins' => 60,
        'hour' => 3600, 'hours' => 3600, 'hr' => 3600, 'hrs' => 3600,
        'day' => 86400, 'days' => 86400,
        'week' => 604800, 'weeks' => 604800,
    ];

    /** Seconds, or null when the string is not a duration we accept. */
    public static function seconds(mixed $value): ?int
    {
        if (! is_string($value) || ! preg_match('/^\s*(\d{1,5})\s*([a-z]+)\s*$/i', $value, $m)) {
            return null;
        }

        $unit = self::UNITS[strtolower($m[2])] ?? null;

        return $unit === null ? null : (int) $m[1] * $unit;
    }

    /** Null when valid, otherwise a readable reason. */
    public static function problem(mixed $value): ?string
    {
        $seconds = self::seconds($value);

        if ($seconds === null) {
            return 'Use a number and a unit, e.g. "30 minutes", "1 hour" or "3 days".';
        }
        if ($seconds < self::MIN_SECONDS) {
            return 'The shortest duration is 1 minute.';
        }
        if ($seconds > self::MAX_SECONDS) {
            return 'The longest duration is 30 days.';
        }

        return null;
    }
}
