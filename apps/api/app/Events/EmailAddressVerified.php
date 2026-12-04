<?php

namespace App\Events;

use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An account's email address was just proven (EmailVerification::markVerified:
 * code entry, the signed link, a social sign-in or an operator override).
 * Fired once per account, after the welcome mail, synchronously.
 *
 * Anything reserved for proven addresses hangs off this (Cloud: applying the
 * promo link that came with the signup).
 */
class EmailAddressVerified
{
    use Dispatchable;

    public function __construct(public User $user) {}
}
