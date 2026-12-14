<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The hand-off between an OAuth callback and the SPA.
 *
 * The callback used to put a 30-day dashboard token straight into the
 * redirect URL (browser history, proxy logs, Referer), and the SPA adopted any
 * ?token= it was given - so an attacker could log a victim into the
 * ATTACKER's account (login CSRF) and harvest whatever they then set up.
 *
 * Now the callback leaves only a one-time code that lives 60 seconds. The SPA
 * trades it via POST together with the nonce it generated before leaving for
 * the provider (sessionStorage, so only the tab that started the flow has
 * it); the nonce's hash rode through the provider inside the encrypted OAuth
 * state. A code minted for someone else's flow fails that check and dies.
 *
 * The code is hashed before it becomes a cache key - a cache dump yields
 * nothing replayable (same reasoning as TwoFactorChallenge).
 */
class SocialExchange
{
    public const TTL_SECONDS = 60;

    /** The nonce the SPA sends to /auth/{provider}/redirect. */
    public const NONCE_PATTERN = '/^[A-Za-z0-9_-]{32,128}$/';

    public static function hashNonce(string $nonce): string
    {
        return hash('sha256', $nonce);
    }

    public static function issue(User $user, string $nonceHash, string $provider, bool $isNew): string
    {
        $code = Str::random(64);

        Cache::put(static::key($code), [
            'user_id' => $user->id,
            'nonce' => $nonceHash,
            'provider' => $provider,
            'new' => $isNew,
        ], self::TTL_SECONDS);

        return $code;
    }

    /**
     * Spend a code. Null for unknown, expired, already used, or a nonce that
     * does not match. A wrong nonce burns the code too, so a link planted on
     * someone else is dead after the first try.
     *
     * @return array{user_id: int, nonce: string, provider: string, new: bool}|null
     */
    public static function consume(string $code, string $nonce): ?array
    {
        $key = static::key($code);

        // Cache::add is atomic on every store we run (database, redis, array):
        // of two racing requests exactly one claims the code.
        if (! Cache::add($key.':claimed', true, self::TTL_SECONDS)) {
            return null;
        }

        $payload = Cache::pull($key);

        if (! is_array($payload) || ! is_string($payload['nonce'] ?? null)) {
            return null;
        }

        return hash_equals($payload['nonce'], static::hashNonce($nonce)) ? $payload : null;
    }

    protected static function key(string $code): string
    {
        return 'social-exchange:'.hash('sha256', $code);
    }
}
