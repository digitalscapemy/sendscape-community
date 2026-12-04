<?php

namespace App\Rules;

use App\Models\User;
use App\Services\EmailBans;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * One person, one email: ali+1@gmail.com, a.li@gmail.com and ALI@gmail.com are
 * one inbox, so they are one account. Same wording as the `unique` rule - the
 * spelling that matched is nobody else's business.
 */
class NotDuplicateEmail implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && User::where('email_canonical', EmailBans::normalize($value))->exists()) {
            $fail('The email has already been taken.');
        }
    }
}
