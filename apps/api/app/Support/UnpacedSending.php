<?php

namespace App\Support;

use App\Contracts\SendPacing;
use App\Models\User;

/** Community default: only the quota and the region throttle pace sending. */
class UnpacedSending implements SendPacing
{
    public function attempt(User $user, int $units): bool
    {
        return true;
    }

    public function release(User $user, int $units): void {}
}
