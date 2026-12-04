<?php

namespace App\Support;

/**
 * The webhook signing scheme, and its reference verifier (the docs show the
 * same algorithm in PHP and Node):
 *
 *   Sendscape-Signature: v1=<hex hmac_sha256(secret, "{timestamp}.{raw body}")>
 *
 * The body bytes on the wire are exactly the bytes that were signed - the
 * job serialises once and sends that string. Verify with a constant-time
 * compare and reject timestamps outside the tolerance window.
 */
final class WebhookSignature
{
    public const TOLERANCE_SECONDS = 300;

    public const USER_AGENT = 'Sendscape-Webhooks/1.0';

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 'v1='.hash_hmac('sha256', "{$timestamp}.{$body}", $secret);
    }

    /**
     * @return array<string, string>
     */
    public static function headers(string $secret, string $body, string $event, string $eventId, int $deliveryId, ?int $timestamp = null): array
    {
        $timestamp ??= now()->getTimestamp();

        return [
            'Content-Type' => 'application/json',
            'User-Agent' => self::USER_AGENT,
            'Sendscape-Event' => $event,
            'Sendscape-Event-Id' => $eventId,
            'Sendscape-Delivery-Id' => (string) $deliveryId,
            'Sendscape-Timestamp' => (string) $timestamp,
            'Sendscape-Signature' => self::sign($secret, $timestamp, $body),
        ];
    }

    /** What a receiver should do. */
    public static function verify(string $secret, string $body, string $timestamp, string $signature, ?int $now = null): bool
    {
        if (! ctype_digit($timestamp)) {
            return false;
        }

        $now ??= now()->getTimestamp();
        if (abs($now - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        return hash_equals(self::sign($secret, (int) $timestamp, $body), $signature);
    }
}
