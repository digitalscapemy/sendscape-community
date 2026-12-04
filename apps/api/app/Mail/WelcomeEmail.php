<?php

namespace App\Mail;

use App\Models\User;
use App\Support\DashboardUrl;

/**
 * Sent once the address is proven - by code, Google, or a superadmin - never to
 * an unverified signup (EmailVerification::markVerified).
 */
class WelcomeEmail extends PlatformMail
{
    public function __construct(public User $user) {}

    public function templateKey(): string
    {
        return 'account.welcome';
    }

    public function templateVars(): array
    {
        return [
            'user_name' => $this->user->name,
            'monthly_limit' => self::num($this->user->monthly_limit),
            'daily_limit' => self::num($this->user->daily_limit),
            'domains_url' => DashboardUrl::to('/domains'),
            'docs_url' => DashboardUrl::public('docs'),
        ];
    }
}
