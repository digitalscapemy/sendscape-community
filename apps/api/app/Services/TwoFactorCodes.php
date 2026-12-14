<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Recovery-code and TOTP consumption, shared by the login challenge and the
 * settings endpoints so the two can never disagree about what "used" means.
 *
 * Both spends are ATOMIC against the database, not the in-memory model: two
 * requests racing with the same code each hold their own copy of the user, and
 * a read-check-save on that copy let both of them through.
 */
class TwoFactorCodes
{
    /** A recovery code carries a hyphen; a TOTP is six digits. */
    public static function looksLikeRecoveryCode(string $code): bool
    {
        return str_contains($code, '-');
    }

    /**
     * Spend a recovery code. Single use: the matched entry is removed.
     *
     * The list is encrypted, so it cannot be matched in SQL. Instead the row is
     * locked and re-read inside a transaction - a concurrent request with the
     * same code waits, then sees it already gone.
     */
    public function consumeRecoveryCode(User $user, string $code): bool
    {
        $code = trim($code);

        $codes = DB::transaction(function () use ($user, $code) {
            $locked = User::whereKey($user->getKey())->lockForUpdate()->first();
            $codes = $locked?->two_factor_recovery_codes ?? [];

            // hash_equals against every entry rather than in_array: a plain
            // comparison leaks the matching position through timing, and eight
            // constant-time comparisons cost nothing.
            $match = null;
            foreach ($codes as $i => $stored) {
                if (hash_equals((string) $stored, $code)) {
                    $match = $i;
                }
            }

            if ($match === null) {
                return null;
            }

            unset($codes[$match]);
            $codes = array_values($codes);
            $locked->forceFill(['two_factor_recovery_codes' => $codes])->save();

            return $codes;
        });

        if ($codes === null) {
            return false;
        }

        // Keep the caller's copy in step (remaining() reads it right after).
        $user->forceFill(['two_factor_recovery_codes' => $codes])->syncOriginalAttribute('two_factor_recovery_codes');

        app(SecurityLog::class)->record('two_factor.recovery_used', $user, [
            'remaining' => count($codes),
        ], $user);

        return true;
    }

    /**
     * Spend a TOTP. The replay guard (two_factor_last_timestep) is advanced by
     * a CONDITIONAL update, so of two requests carrying the same code exactly
     * one matches the row - the other finds the step already taken.
     */
    public function consumeTotp(User $user, string $code, TwoFactor $twoFactor): bool
    {
        $step = $twoFactor->verify(
            (string) $user->two_factor_secret,
            $code,
            // A code already accepted in this timestep is dead, even though it
            // is still valid for the rest of its 30 seconds.
            $user->two_factor_last_timestep
        );

        if ($step === null) {
            return false;
        }

        $claimed = User::whereKey($user->getKey())
            ->where(fn ($q) => $q->whereNull('two_factor_last_timestep')->orWhere('two_factor_last_timestep', '<', $step))
            ->update(['two_factor_last_timestep' => $step]);

        if ($claimed !== 1) {
            return false;
        }

        $user->forceFill(['two_factor_last_timestep' => $step])->syncOriginalAttribute('two_factor_last_timestep');

        return true;
    }

    public function remaining(User $user): int
    {
        return count($user->two_factor_recovery_codes ?? []);
    }
}
