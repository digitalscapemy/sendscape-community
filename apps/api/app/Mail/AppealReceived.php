<?php

namespace App\Mail;

use App\Models\Appeal;
use App\Models\User;
use App\Support\DashboardUrl;

class AppealReceived extends PlatformMail
{
    public function __construct(public User $user, public Appeal $appeal) {}

    public function templateKey(): string
    {
        return 'appeal.received';
    }

    public function templateVars(): array
    {
        return [
            'user_name' => $this->user->name,
            'reference' => $this->appeal->reference,
            'response_days' => (string) config('policies.appeals.target_response_business_days', 2),
            'appeal_url' => DashboardUrl::to('/appeals/'.$this->appeal->id),
        ];
    }
}
