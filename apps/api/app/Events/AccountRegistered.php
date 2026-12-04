<?php

namespace App\Events;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * A brand-new account was just created (register form or a social sign-up),
 * before its verification code is issued. Core does nothing with it; the
 * Cloud edition listens to record where the signup came from (country,
 * visitor, referral, promo, ad attribution).
 *
 * $context carries the visitor's raw, untrusted signup hints, bounded in
 * length only: referral_code, promo, attribution. Listeners normalise them
 * and must never throw - nothing here is worth a failed signup.
 */
final class AccountRegistered
{
    /**
     * @param  'password'|'google'|'github'|string  $via
     * @param  array{referral_code?: ?string, promo?: ?string, attribution?: mixed}  $context
     */
    public function __construct(
        public readonly User $user,
        public readonly Request $request,
        public readonly string $via,
        public readonly array $context = [],
    ) {}
}
