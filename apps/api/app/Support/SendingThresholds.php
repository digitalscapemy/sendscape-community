<?php

namespace App\Support;

use App\Services\SuppressionService;

/**
 * The numbers the review and kill-switch rules actually use, in one readable shape.
 *
 * Read straight from SuppressionService's constants (which are what pause an
 * account) so the Health page, the public Sending Rules page and the email
 * copy can never drift from enforcement. Rates are fractions (0.05 = 5%).
 */
class SendingThresholds
{
    public static function warningFactor(): float
    {
        return (float) config('notifications.reputation_warning_factor', 0.5);
    }

    public static function all(): array
    {
        $f = self::warningFactor();

        return [
            // limit = the published limit: crossing it opens a review and
            // sending continues. pause_limit = the automatic pause, only on
            // at least pause_min_volume sends.
            'bounce_rate' => [
                'limit' => SuppressionService::BOUNCE_RATE_LIMIT,
                'warn_at' => SuppressionService::BOUNCE_RATE_LIMIT * $f,
                'pause_limit' => (float) config('security.bounce_pause.rate'),
                // Bounces pause on a COUNT, not on volume (config
                // security.bounce_pause, SuppressionService::bouncePause):
                // over pause_limit with pause_min_count hard bounces in the
                // window, or at severe_limit with severe_min_count.
                'pause_min_volume' => SuppressionService::WINDOW_MIN_VOLUME,
                'pause_min_count' => (int) config('security.bounce_pause.min'),
                'severe_limit' => (float) config('security.bounce_pause.severe_rate'),
                'severe_min_count' => (int) config('security.bounce_pause.severe_min'),
            ],
            'complaint_rate' => [
                'limit' => SuppressionService::COMPLAINT_RATE_LIMIT,
                'warn_at' => SuppressionService::COMPLAINT_RATE_LIMIT * $f,
                'pause_limit' => SuppressionService::PAUSE_COMPLAINT_RATE_LIMIT,
                // Far over the limit: pauses at any volume (past the floors).
                'severe_limit' => SuppressionService::SEVERE_COMPLAINT_RATE,
                'severe_min_count' => SuppressionService::SEVERE_MIN_COMPLAINTS,
            ],
            // The complaint pause floor; bounce_rate carries its own.
            'pause_min_volume' => SuppressionService::PAUSE_MIN_VOLUME,
            'window_hours' => SuppressionService::WINDOW_HOURS,
            'window_min_volume' => SuppressionService::WINDOW_MIN_VOLUME,
            'window_min_bounces' => SuppressionService::MIN_BOUNCES,
            'lifetime_min_volume' => SuppressionService::MIN_VOLUME_FOR_RATE,
            'min_complaints_to_pause' => SuppressionService::MIN_COMPLAINTS_TO_PAUSE,
            'warning_factor' => $f,
            // A flagged account (phishing check, last 7 days) is paused on its
            // first complaint whatever the volume.
            'flag_lookback_days' => 7,
        ];
    }
}
