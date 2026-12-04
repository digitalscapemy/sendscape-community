<?php

namespace App\Services;

use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Writer for the append-only security and account-control ledger.
 *
 * NEVER pass through here: passwords, TOTP or recovery codes, API key or SMTP
 * plaintext, Sanctum tokens, or whole request bodies. `meta` is for small
 * identifying context only - an id, a name, a from/to pair.
 *
 * Every write is swallowed and logged on failure. An audit write must never
 * break the action it is auditing - the same never-block posture as the SES
 * puts in DomainController.
 */
class SecurityLog
{
    public const ACTOR_USER = 'user';

    public const ACTOR_SUPERADMIN = 'superadmin';

    public const ACTOR_SYSTEM = 'system';

    /**
     * @param  User|null  $subject  Whose account this happened to.
     * @param  array<string, mixed>  $meta
     * @param  User|null  $actor  Who did it. Defaults to the signed-in user.
     */
    public function record(string $event, ?User $subject, array $meta = [], ?User $actor = null): void
    {
        try {
            $actor ??= auth()->user();

            $row = new SecurityEvent;
            $row->forceFill([
                'user_id' => $subject?->id,
                'actor_id' => $actor?->id,
                'actor_type' => $this->actorType($subject, $actor),
                'event' => $event,
                'ip_address' => request()?->ip(),
                'user_agent' => Str::limit((string) request()?->userAgent(), 255, ''),
                'meta' => $meta ?: null,
                'created_at' => now(),
            ]);

            // Its own (nested = SAVEPOINT) transaction: on Postgres a failed
            // statement aborts the enclosing transaction, so a caller that
            // records inside one would otherwise lose its own work even
            // though this catch swallowed the error. SQLite cannot show this.
            DB::transaction(fn () => $row->save());
        } catch (Throwable $e) {
            Log::warning('security log write failed', [
                'event' => $event,
                'user_id' => $subject?->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * A failed sign-in, recorded at most once per email+IP per minute.
     *
     * Logging every attempt would turn the login form into unbounded write
     * amplification - a spray of 10k guesses would be 10k rows. Only an
     * existing, non-purged account is recorded at all: the victim still sees
     * "someone is trying", and an attacker enumerating addresses writes
     * nothing. Same in-controller RateLimiter pattern as
     * SmtpRelayController::authenticate's lockout.
     */
    public function recordFailedLogin(?User $subject, string $email): void
    {
        if (! $subject || $subject->isPurged()) {
            return;
        }

        $key = 'seclog:login-failed:'.sha1(mb_strtolower($email).'|'.request()?->ip());

        if (RateLimiter::tooManyAttempts($key, 1)) {
            return;
        }

        RateLimiter::hit($key, 60);

        $this->record('auth.login_failed', $subject, [], $subject);
    }

    protected function actorType(?User $subject, ?User $actor): string
    {
        if (! $actor) {
            return self::ACTOR_SYSTEM;
        }

        // An operator acting on somebody else's account. Self-service by an
        // operator on their own account is still ordinary user activity.
        if ($actor->is_superadmin && $subject && $actor->id !== $subject->id) {
            return self::ACTOR_SUPERADMIN;
        }

        return self::ACTOR_USER;
    }
}
