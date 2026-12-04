<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * Minting a dashboard token, in one place.
 *
 * Two call sites issue these - password login and the Google callback - and
 * they must not drift, or half the sessions in a customer's device list would
 * have no origin recorded.
 */
class DashboardToken
{
    public const NAME = 'dashboard';

    /**
     * Lifetime of a sign-in WITHOUT "Remember me". The SPA also keeps such a
     * token in sessionStorage, so closing the browser ends it sooner; this is
     * the server-side ceiling for a tab left open. A remembered token keeps
     * Sanctum's global expiration (30 days).
     */
    public const SHORT_HOURS = 12;

    /** @return string The plaintext token. */
    public static function mint(User $user, bool $remember = true): string
    {
        $token = $remember
            ? $user->createToken(self::NAME)
            : $user->createToken(self::NAME, ['*'], now()->addHours(self::SHORT_HOURS));

        // Stamped at creation: "where this session started" is what a person
        // actually recognises in a list. saveQuietly - a token has no
        // observers and this must not fire model events on the login path.
        $token->accessToken->forceFill([
            'ip_address' => request()?->ip(),
            'user_agent' => Str::limit((string) request()?->userAgent(), 255, ''),
        ])->saveQuietly();

        return $token->plainTextToken;
    }
}
