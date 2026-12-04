<?php

namespace App\Rules;

use App\Services\EmailBans;
use App\Support\Brand;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses an address an operator has permanently banned (EmailBans).
 *
 * The message is deliberately generic. It does confirm the address is
 * refused, but no more than `unique:users,email` already confirms that an
 * address is taken.
 */
class NotBannedEmail implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && app(EmailBans::class)->isBanned($value)) {
            $fail('This email address cannot be used to create an account. Contact '.Brand::supportEmail().'.');
        }
    }
}
