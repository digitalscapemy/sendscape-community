<?php

namespace App\Mail;

use App\Models\Domain;
use App\Support\DashboardUrl;

/** An unverified domain reached its deadline and was removed. */
class DomainAutoRemoved extends PlatformMail
{
    public function __construct(public Domain $domain, public int $days) {}

    public function templateKey(): string
    {
        return 'domain.removed';
    }

    public function templateVars(): array
    {
        return [
            'user_name' => $this->domain->user?->name,
            'domain' => $this->domain->domain,
            'days' => (string) $this->days,
            'domains_url' => DashboardUrl::to('/domains'),
        ];
    }
}
