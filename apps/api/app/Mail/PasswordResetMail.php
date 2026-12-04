<?php

namespace App\Mail;

use App\Models\User;
use App\Support\DashboardUrl;

class PasswordResetMail extends PlatformMail
{
    public function __construct(public User $user, public string $token) {}

    public function templateKey(): string
    {
        return 'security.password_reset';
    }

    public function templateVars(): array
    {
        return [
            'user_name' => $this->user->name,
            'reset_url' => DashboardUrl::public('reset-password?'.http_build_query([
                'token' => $this->token,
                'email' => $this->user->email,
            ])),
            'expires_minutes' => (int) config('auth.passwords.users.expire', 60),
        ];
    }
}
