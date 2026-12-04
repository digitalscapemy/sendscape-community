<?php

namespace App\Mail;

use App\Models\Domain;
use App\Support\DashboardUrl;

/** Domain verification landed, one way or the other. $verified picks which. */
class DomainStatusChanged extends PlatformMail
{
    public function __construct(public Domain $domain, public bool $verified) {}

    public function templateKey(): string
    {
        return $this->verified ? 'domain.verified' : 'domain.failed';
    }

    public function templateVars(): array
    {
        $vars = [
            'user_name' => $this->domain->user?->name,
            'domain' => $this->domain->domain,
            'domain_url' => DashboardUrl::to('/domains/'.$this->domain->id),
        ];

        // The failure mail names the auto-removal date (config/domains.php).
        if (! $this->verified) {
            $vars['delete_on'] = $this->domain->user?->formatForUser($this->domain->auto_delete_at, 'd M Y') ?? '';
        }

        return $vars;
    }
}
