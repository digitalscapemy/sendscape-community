<?php

namespace App\Support;

use App\Contracts\AccountHook;
use App\Models\User;

/** No-op AccountHook to extend: override only the steps a hook needs. */
abstract class BaseAccountHook implements AccountHook
{
    public function deletionBlocker(User $user): ?string
    {
        return null;
    }

    public function beforePurge(User $user): void {}

    public function purging(User $user): void {}

    public function keepsTombstone(User $user): bool
    {
        return false;
    }

    public function tombstoneAttributes(User $user): array
    {
        return [];
    }
}
