<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cloudflare Turnstile verification for the register form.
 *
 * Inert until a secret is configured (see config/security.php), so dev and the
 * test suite register without a token and a half-filled deploy does not lock
 * signups. Once configured it is mandatory: a missing token, a rejected token
 * and an unreachable verifier all fail the request, because a check that can
 * be skipped by breaking it is not a check.
 */
class Turnstile implements ValidationRule
{
    public function __construct(private readonly ?string $ip = null) {}

    /** Whether the check is switched on. Also gates the site key in /auth/config. */
    public static function configured(): bool
    {
        return (string) config('security.turnstile.secret') !== ''
            && (string) config('security.turnstile.site_key') !== '';
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! static::configured()) {
            return;
        }

        if (! is_string($value) || trim($value) === '') {
            $fail('Please complete the anti-spam check and try again.');

            return;
        }

        try {
            $response = Http::asForm()
                ->timeout((int) config('security.turnstile.timeout', 5))
                ->post((string) config('security.turnstile.verify_url'), array_filter([
                    'secret' => (string) config('security.turnstile.secret'),
                    'response' => $value,
                    // Cloudflare scores the token against the IP it was issued
                    // to; omitted rather than sent empty when we have none.
                    'remoteip' => $this->ip,
                ]));
        } catch (\Throwable $e) {
            // Deliberately fail closed. Logged so an outage is diagnosable
            // rather than looking like a wave of bad tokens.
            Log::warning('turnstile.unreachable', ['message' => $e->getMessage()]);
            $fail('Could not verify the anti-spam check. Please try again in a moment.');

            return;
        }

        if (! $response->successful() || $response->json('success') !== true) {
            Log::info('turnstile.rejected', [
                'codes' => $response->json('error-codes') ?? [],
            ]);
            $fail('The anti-spam check did not pass. Please try again.');
        }
    }
}
