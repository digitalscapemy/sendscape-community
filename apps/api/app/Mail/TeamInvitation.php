<?php

namespace App\Mail;

use App\Models\Invitation;
use App\Models\User;
use App\Support\DashboardUrl;

/**
 * Addressed to an EMAIL, not a User - the invitee may have no account yet,
 * which is why this is the one Mailable sent through
 * PlatformMailer::sendToAddress rather than send().
 */
class TeamInvitation extends PlatformMail
{
    public function __construct(
        public Invitation $invitation,
        public User $inviter,
        public string $token,
    ) {}

    public function templateKey(): string
    {
        return 'team.invitation';
    }

    public function templateVars(): array
    {
        return [
            'inviter_name' => $this->inviter->name,
            'account_name' => $this->invitation->account?->name ?? 'a Sendscape account',
            'role' => $this->invitation->role,
            'is_viewer' => $this->invitation->role === 'viewer' ? '1' : '',
            'invite_email' => $this->invitation->email,
            'accept_url' => DashboardUrl::public('invite/'.$this->token),
            'expires_on' => $this->invitation->expires_at?->format('d M Y'),
        ];
    }
}
