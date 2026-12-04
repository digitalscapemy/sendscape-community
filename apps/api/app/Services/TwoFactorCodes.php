<?php

namespace App\Services;

use App\Models\User;

/**
 * Recovery-code consumption, shared by the login challenge and the settings
 * endpoints so the two can never disagree about what "used" means.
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
     */
    public function consumeRecoveryCode(User $user, string $code): bool
    {
        $codes = $user->two_factor_recovery_codes ?? [];
        $code = trim($code);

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
            return false;
        }

        unset($codes[$match]);
        $user->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();

        app(SecurityLog::class)->record('two_factor.recovery_used', $user, [
            'remaining' => count($codes),
        ], $user);

        return true;
    }

    public function remaining(User $user): int
    {
        return count($user->two_factor_recovery_codes ?? []);
    }
}
