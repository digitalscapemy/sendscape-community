<?php

namespace App\Contracts;

use App\Models\User;

/**
 * Extra checks on a brand-new account, after the row exists and before its
 * verification code is sent (register form and social signup alike).
 *
 * Core binds none: signups are already gated by the disposable and blocked
 * domain lists, Turnstile and `signups_enabled`. Cloud adds burst alerts and
 * per-domain holds. Implementations never throw: a bug here must not be
 * able to fail a signup.
 */
interface SignupGuard
{
    public function registered(User $user): void;
}
