<?php

namespace App\Mail;

use App\Models\User;
use App\Services\EmailVerification;

/**
 * The six-digit verification code. Sent at signup and on every resend; the
 * welcome mail waits until the address is proven (EmailVerification::markVerified).
 */
class VerifyEmailMail extends PlatformMail
{
    public function __construct(public User $user, public string $code) {}

    public function templateKey(): string
    {
        return 'account.verify_email';
    }

    public function templateVars(): array
    {
        return [
            'user_name' => $this->user->name,
            'user_email' => $this->user->email,
            'code' => $this->code,
            'minutes' => EmailVerification::TTL_MINUTES,
        ];
    }
}
