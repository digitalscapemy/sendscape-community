<?php

namespace App\Mail;

use App\Models\Broadcast;
use App\Support\DashboardUrl;

class BroadcastFinished extends PlatformMail
{
    public function __construct(public Broadcast $broadcast, public int $sent, public int $failed) {}

    public function templateKey(): string
    {
        return $this->couldNotStart() ? 'broadcast.failed' : 'broadcast.finished';
    }

    public function templateVars(): array
    {
        return [
            'user_name' => $this->broadcast->user?->name,
            'broadcast_subject' => $this->broadcast->subject,
            'sent' => self::num($this->sent),
            'failed' => self::num($this->failed),
            'has_failures' => $this->failed > 0 ? '1' : '',
            'error' => $this->broadcast->error ?: 'Sending stopped before any recipient was reached.',
            'broadcast_url' => DashboardUrl::to('/broadcasts/'.$this->broadcast->id),
        ];
    }

    /** Failed before a single recipient was reached (a scheduled send refused at fire time, or a stall at zero). */
    public function couldNotStart(): bool
    {
        return $this->broadcast->status === 'failed' && $this->sent === 0;
    }
}
