<?php

namespace App\Services;

use App\Events\EmailAddressVerified;
use App\Mail\VerifyEmailMail;
use App\Mail\WelcomeEmail;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The emailed six-digit code that proves an address, and the one path that
 * marks it verified.
 *
 * Verification gates the WHOLE dashboard (see EnsureEmailVerified), so this is
 * what stands between a signup bot and anything at all. One live code per user:
 * issuing overwrites, a correct entry clears it, MAX_ATTEMPTS wrong entries burn
 * it. Stored as an HMAC keyed on APP_KEY, so a database read alone cannot
 * verify anyone.
 */
class EmailVerification
{
    public const TTL_MINUTES = 15;

    /** Between two codes for the same user, so the resend button is not a mail cannon. */
    public const COOLDOWN_SECONDS = 60;

    public const MAX_ATTEMPTS = 5;

    /**
     * Per user per day, across codes. MAX_ATTEMPTS is per code and a new code
     * resets it, so on its own it allowed 5 guesses a minute for ever - an
     * unbounded walk of a million codes that eventually verifies an address
     * the guesser does not own (and with it, invitations sent to it).
     */
    public const DAILY_WRONG_ATTEMPTS = 20;

    public const DAILY_CODES = 10;

    /**
     * Mail a fresh code unless one went out inside the cooldown.
     *
     * @return array{sent: bool, retry_after: int} retry_after = seconds until a
     *                                             new code may be requested
     */
    public function issue(User $user): array
    {
        // A held account gets no mail until an operator approves it.
        if ($user->email_verified_at !== null || $user->isHeld()) {
            return ['sent' => false, 'retry_after' => 0];
        }

        $wait = $this->cooldownRemaining($user);
        if ($wait > 0) {
            return ['sent' => false, 'retry_after' => $wait];
        }

        $daily = 'email-verify-codes:'.$user->id;
        if (RateLimiter::tooManyAttempts($daily, self::DAILY_CODES)) {
            return ['sent' => false, 'retry_after' => RateLimiter::availableIn($daily)];
        }
        RateLimiter::hit($daily, 86400);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $user->forceFill([
            'email_verification_code' => $this->hash($user, $code),
            'email_verification_sent_at' => now(),
            'email_verification_attempts' => 0,
        ])->save();

        // No dedupe key: the cooldown above is the rate limit, and every
        // issued code must actually reach the inbox or it cannot be entered.
        app(PlatformMailer::class)->send($user, 'account.verify_email', new VerifyEmailMail($user, $code));

        return ['sent' => true, 'retry_after' => self::COOLDOWN_SECONDS];
    }

    /**
     * Check an entered code. Returns null on success, otherwise the reason:
     * `expired` (none live - request a new one), `too_many_attempts`, `invalid`.
     */
    public function attempt(User $user, string $code): ?string
    {
        if ($user->email_verified_at !== null) {
            return null;
        }

        if (! $this->hasLiveCode($user)) {
            return 'expired';
        }

        $wrong = 'email-verify-wrong:'.$user->id;
        if ($user->email_verification_attempts >= self::MAX_ATTEMPTS
            || RateLimiter::tooManyAttempts($wrong, self::DAILY_WRONG_ATTEMPTS)) {
            return 'too_many_attempts';
        }

        if (! hash_equals((string) $user->email_verification_code, $this->hash($user, trim($code)))) {
            $user->increment('email_verification_attempts');
            RateLimiter::hit($wrong, 86400);

            return $user->email_verification_attempts >= self::MAX_ATTEMPTS ? 'too_many_attempts' : 'invalid';
        }

        $this->markVerified($user, 'email.verified', $user);

        return null;
    }

    /**
     * The one place an address becomes verified - code entry, the legacy signed
     * link and the superadmin override all land here. Idempotent: an
     * already-verified user keeps their timestamp and writes no second ledger row.
     *
     * The welcome mail goes out HERE rather than at signup, so an address nobody
     * proved never receives anything but the code itself. Its `welcome` dedupe
     * key means users who already had one at signup do not get a second.
     */
    public function markVerified(User $user, string $event, ?User $actor = null): void
    {
        if ($user->email_verified_at !== null) {
            return;
        }

        $user->forceFill([
            'email_verified_at' => now(),
            'email_verification_code' => null,
            'email_verification_sent_at' => null,
            'email_verification_attempts' => 0,
        ])->save();

        app(SecurityLog::class)->record($event, $user, [], $actor);
        app(PlatformMailer::class)->send($user, 'account.welcome', new WelcomeEmail($user), 'welcome');

        // Whatever is reserved for proven addresses (Cloud: a promo link that
        // came with the signup) is applied now, not before.
        EmailAddressVerified::dispatch($user);
    }

    public function cooldownRemaining(User $user): int
    {
        $sent = $user->email_verification_sent_at;
        if ($sent === null) {
            return 0;
        }

        return max(0, self::COOLDOWN_SECONDS - (int) $sent->diffInSeconds(now()));
    }

    protected function hasLiveCode(User $user): bool
    {
        return $user->email_verification_code !== null
            && $user->email_verification_sent_at !== null
            && $user->email_verification_sent_at->gt(now()->subMinutes(self::TTL_MINUTES));
    }

    /** Bound to the user AND the address, so a code mailed to one email can never verify a later one. */
    protected function hash(User $user, string $code): string
    {
        return hash_hmac('sha256', $user->id.'|'.mb_strtolower((string) $user->email).'|'.$code, (string) config('app.key'));
    }
}
