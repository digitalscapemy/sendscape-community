<?php

namespace App\Support;

use App\Contracts\SignupGuard;
use App\Models\User;

/** Community default: no checks beyond the signup form's own rules. */
class NoSignupChecks implements SignupGuard
{
    public function registered(User $user): void {}
}
