<?php

namespace App\Support;

use App\Models\Invitation;

/** Whether a new account may be created for an address (security.signups_enabled). */
final class Signups
{
    public const CLOSED_MESSAGE = 'Signups are closed on this instance. Ask an administrator for an invitation.';

    public static function open(): bool
    {
        return (bool) config('security.signups_enabled', true);
    }

    /** Closed signups still let an invited person in. */
    public static function allows(string $email): bool
    {
        return self::open() || Invitation::query()
            ->where('email', Invitation::normalizeEmail($email))
            ->where('expires_at', '>', now())
            ->exists();
    }
}
