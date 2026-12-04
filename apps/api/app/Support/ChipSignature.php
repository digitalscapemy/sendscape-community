<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * CHIP signs every callback with a base64 RSA PKCS#1 v1.5 signature over the
 * SHA-256 digest of the RAW request body. Shared by both receivers, which
 * differ only in WHICH key they verify against:
 *
 *   - the per-purchase success_callback uses the ACCOUNT-wide key
 *     (GET /public_key/, or a superadmin override);
 *   - a registered account-level webhook uses that WEBHOOK's own key,
 *     handed back once when it was created.
 *
 * 🔒 Swapping the two rejects every delivery with a 403, which looks exactly
 * like an attack and is really a configuration mistake. The caller resolves
 * the key; this class only does the maths.
 */
final class ChipSignature
{
    public static function verify(string $raw, ?string $signature, ?string $pem, string $context): bool
    {
        if (! $signature) {
            Log::warning("chip: {$context} missing X-Signature header");

            return false;
        }

        if (! $pem) {
            Log::error("chip: no public key available to verify {$context}");

            return false;
        }

        try {
            $key = openssl_pkey_get_public($pem);

            if ($key === false) {
                Log::error("chip: {$context} public key is not a valid PEM");

                return false;
            }

            $valid = openssl_verify($raw, base64_decode($signature), $key, OPENSSL_ALGO_SHA256) === 1;

            if (! $valid) {
                Log::warning("chip: {$context} signature verification failed");
            }

            return $valid;
        } catch (\Throwable $e) {
            Log::warning("chip: {$context} signature verification errored", ['error' => $e->getMessage()]);

            return false;
        }
    }
}
