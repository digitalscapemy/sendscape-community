<?php

namespace App\Mail;

use App\Models\Domain;
use App\Support\DashboardUrl;
use App\Support\SesRegions;

/** An operator moved a domain to another region: its DNS records must change. */
class DomainRegionMoved extends PlatformMail
{
    public function __construct(public Domain $domain, public string $fromRegion) {}

    public function templateKey(): string
    {
        return 'domain.region_moved';
    }

    public function templateVars(): array
    {
        return [
            'user_name' => $this->domain->user?->name,
            'domain' => $this->domain->domain,
            'from_region' => SesRegions::label($this->fromRegion),
            'to_region' => SesRegions::label($this->domain->region),
            'domain_url' => DashboardUrl::to('/domains/'.$this->domain->id),
        ];
    }
}
