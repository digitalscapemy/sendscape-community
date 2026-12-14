<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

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

    /**
     * How recent a sign-in must be to stand in for a password re-entry.
     * See signedInRecently().
     */
    public const RECENT_SIGNIN_MINUTES = 15;

    /**
     * Whether the session making this request was minted moments ago.
     *
     * The step-up for a password-less (Google/GitHub-only) account, which has
     * no password to re-enter before setting its first one or enrolling 2FA.
     * Such an account can only get a dashboard token by completing the OAuth
     * flow (plus its 2FA challenge, if on), so a token younger than the window
     * IS a fresh re-authentication - the "sudo mode" shape. A long-lived or
     * stolen session cannot pass it without going back through the provider.
     *
     * Anything that is not a real stored token (a TransientToken, a test
     * double) carries no creation time and fails closed.
     */
    public static function signedInRecently(User $user, int $minutes = self::RECENT_SIGNIN_MINUTES): bool
    {
        $token = $user->currentAccessToken();
        $created = $token instanceof PersonalAccessToken ? $token->getAttribute('created_at') : null;

        return $created instanceof \DateTimeInterface
            && $created->getTimestamp() >= now()->subMinutes($minutes)->getTimestamp();
    }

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
