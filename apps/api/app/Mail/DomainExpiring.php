<?php

namespace App\Mail;

use App\Models\Domain;
use App\Support\DashboardUrl;

/** An unverified domain is about to be removed (domains:prune-unverified). */
class DomainExpiring extends PlatformMail
{
    public function __construct(public Domain $domain) {}

    public function templateKey(): string
    {
        return 'domain.expiring';
    }

    public function templateVars(): array
    {
        $user = $this->domain->user;
        $deadline = $this->domain->auto_delete_at;

        return [
            'user_name' => $user?->name,
            'domain' => $this->domain->domain,
            'delete_on' => $user?->formatForUser($deadline, 'd M Y') ?? '',
            'days_left' => (string) max(1, (int) ceil(now()->diffInHours($deadline ?? now(), false) / 24)),
            'domain_url' => DashboardUrl::to('/domains/'.$this->domain->id),
        ];
    }
}
