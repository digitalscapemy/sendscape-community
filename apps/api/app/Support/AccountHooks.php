<?php

namespace App\Support;

use App\Contracts\AccountHook;

/** The AccountHook implementations an edition package registered. */
final class AccountHooks
{
    /** Container tag edition packages put their AccountHook classes under. */
    public const TAG = 'sendscape.account-hooks';

    /** @return list<AccountHook> */
    public static function all(): array
    {
        return array_values(iterator_to_array(app()->tagged(self::TAG), false));
    }

    private function __construct() {}
}
