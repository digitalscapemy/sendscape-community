<?php

namespace App\Support;

use Throwable;

final class EmailDomain
{
    /** The registrable domain of an address, so mail.x.com and x.com count as one. */
    public static function registrable(string $email): ?string
    {
        $email = mb_strtolower(trim($email));
        $at = mb_strrpos($email, '@');

        if ($at === false) {
            return null;
        }

        $host = mb_substr($email, $at + 1);

        if ($host === '') {
            return null;
        }

        try {
            return PublicSuffixList::current()->registrableDomain($host) ?? $host;
        } catch (Throwable) {
            return $host;
        }
    }
}
