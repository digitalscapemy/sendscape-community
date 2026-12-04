<?php

namespace App\Mail;

use App\Models\Appeal;
use App\Models\User;
use App\Support\DashboardUrl;

class AppealNeedsInfo extends PlatformMail
{
    public function __construct(public User $user, public Appeal $appeal, public string $message) {}

    public function templateKey(): string
    {
        return 'appeal.needs_info';
    }

    public function templateVars(): array
    {
        return [
            'user_name' => $this->user->name,
            'reference' => $this->appeal->reference,
            'message' => $this->message,
            'appeal_url' => DashboardUrl::to('/appeals/'.$this->appeal->id),
        ];
    }
}
