<?php

namespace App\Rules;

use App\Services\DomainBlocklist;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses a signup address under an operator-blocked domain (DomainBlocklist).
 * Same wording as NotDisposableEmail on purpose: the person on the other end
 * learns the provider is refused, not that we singled it out.
 */
class NotBlockedDomainEmail implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && app(DomainBlocklist::class)->isBlockedEmail($value)) {
            $fail('That email provider is not accepted. Please sign up with a permanent address.');
        }
    }
}
