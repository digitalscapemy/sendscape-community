<?php

namespace App\Support;

/**
 * Customers must never learn which upstream provider delivers their mail.
 * Our own wording never names it (SendCore::*_LOG), but some text comes
 * straight from the provider's event feed and is shown to customers - bounce
 * and delay diagnostics, the receiving server's SMTP response - and that text
 * can say "Amazon SES has suppressed sending..." or quote an
 * `*.amazonses.com` host. Every such string passes through scrub() before it
 * is stored, so the dashboard, GET /v1/emails, CSV export and webhooks are
 * all clean.
 */
final class ProviderText
{
    /** Ordered: longer phrases before the shorter words inside them. */
    private const REPLACE = [
        '/\bAmazon\s+Simple\s+Email\s+Service\b/i' => 'Sendscape',
        '/\bAmazon\s+Web\s+Services\b/i' => 'Sendscape',
        '/\bAmazon\s+SES\b/i' => 'Sendscape',
        // Any host under the provider's mail or cloud domains.
        '/\b[a-z0-9.-]*\.?(?:amazonses|amazonaws)\.com\b/i' => '{mail_host}',
        '/\barn:aws:[^\s"\']+/i' => '[redacted]',
        '/\bSES\b/' => 'Sendscape',
        '/\bAWS\b/' => 'Sendscape',
        // A bare "Amazon" is left alone: it can be a recipient's own domain
        // (someone@amazon.com) quoted by the receiving server.
    ];

    public static function scrub(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }

        $with = array_map(
            fn (string $r) => str_replace(['{mail_host}', 'Sendscape'], ['mail.'.Brand::host(), Brand::name()], $r),
            array_values(self::REPLACE),
        );

        return preg_replace(array_keys(self::REPLACE), $with, $text) ?? $text;
    }
}
