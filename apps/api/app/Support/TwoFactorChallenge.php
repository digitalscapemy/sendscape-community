<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The intermediate state between "password accepted" and "signed in".
 *
 * A challenge is deliberately NOT a Sanctum token. The tempting design is a
 * token with abilities like ['2fa:challenge'] - but auth:sanctum does NOT
 * check abilities; enforcement is opt-in per route. Every one of the ~60
 * dashboard routes would authenticate such a token today, and one forgotten
 * route would be a complete auth bypass.
 *
 * So: an opaque random id whose SHA-256 is a cache key pointing at a user id,
 * expiring in five minutes. It carries no abilities, is accepted by exactly
 * one route, and cannot be exchanged for a usable token without a valid TOTP
 * or recovery code. Hashing the id before using it as a key means a cache dump
 * yields nothing replayable - the same reasoning as api_keys storing a sha256.
 *
 * Lives in the cache, which is CACHE_STORE=database here. Switching that to
 * `file` would break 2FA login the moment the backend runs a second replica.
 */
class TwoFactorChallenge
{
    public const TTL_SECONDS = 300;

    /** Five wrong codes destroys the challenge, so a leaked id cannot be walked. */
    public const MAX_ATTEMPTS = 5;

    public static function issue(User $user, bool $remember = true): string
    {
        $id = Str::random(64);

        Cache::put(static::key($id), [
            'user_id' => $user->id,
            // "Remember me" from the password step, carried to the token.
            'remember' => $remember,
            'attempts' => 0,
            // Stored so a re-put after a wrong guess cannot extend the window.
            'expires_at' => now()->addSeconds(self::TTL_SECONDS)->getTimestamp(),
        ], self::TTL_SECONDS);

        return $id;
    }

    /** @return array{user_id: int, remember?: bool, attempts: int, expires_at: int}|null */
    public static function peek(string $id): ?array
    {
        $state = Cache::get(static::key($id));

        return is_array($state) ? $state : null;
    }

    /**
     * Record a failed attempt. Returns false once the challenge is spent.
     *
     * The remaining TTL is recomputed from the ORIGINAL expiry - re-putting
     * with a fresh five minutes would let an attacker extend their own window
     * simply by guessing.
     */
    public static function fail(string $id, array $state): bool
    {
        $state['attempts']++;

        if ($state['attempts'] >= self::MAX_ATTEMPTS) {
            static::forget($id);

            return false;
        }

        $remaining = max(1, $state['expires_at'] - now()->getTimestamp());
        Cache::put(static::key($id), $state, $remaining);

        return true;
    }

    /**
     * Take the challenge out of the cache in one step. Null when it was
     * already used (or never existed): the caller that gets the state is the
     * one that finishes the sign-in.
     *
     * @return array{user_id: int, remember?: bool, attempts: int, expires_at: int}|null
     */
    public static function pull(string $id): ?array
    {
        $state = Cache::pull(static::key($id));

        return is_array($state) ? $state : null;
    }

    public static function forget(string $id): void
    {
        Cache::forget(static::key($id));
    }

    protected static function key(string $id): string
    {
        return '2fa-challenge:'.hash('sha256', $id);
    }
}
