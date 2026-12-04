<?php

namespace App\Mail;

use App\Models\Appeal;
use App\Models\User;
use App\Support\DashboardUrl;
use Carbon\CarbonInterface;

class AppealDecided extends PlatformMail
{
    public function __construct(public User $user, public Appeal $appeal, public ?CarbonInterface $retryAfter = null) {}

    public function templateKey(): string
    {
        return 'appeal.decided';
    }

    public function templateVars(): array
    {
        $approved = $this->appeal->status === Appeal::APPROVED;
        $p = $this->appeal->probation ?? [];

        return [
            'user_name' => $this->user->name,
            'reference' => $this->appeal->reference,
            'decision' => $approved ? 'approved' : 'not approved',
            'approved' => $approved ? '1' : '',
            'decision_reason' => (string) $this->appeal->decision_reason,
            'probation_limit' => isset($p['daily_limit']) ? number_format((int) $p['daily_limit']) : '',
            'probation_until' => isset($p['until']) ? date('j M Y', strtotime($p['until'])) : '',
            'can_retry' => ! $approved && $this->retryAfter ? '1' : '',
            'retry_after' => $this->retryAfter?->format('j M Y') ?? '',
            'appeal_url' => DashboardUrl::to('/appeals/'.$this->appeal->id),
        ];
    }
}
