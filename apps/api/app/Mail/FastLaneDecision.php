<?php

namespace App\Mail;

use App\Models\Domain;
use App\Models\FastLaneRequest;
use App\Support\DashboardUrl;

/** Fast lane for a domain was approved, rejected or revoked ($outcome). */
class FastLaneDecision extends PlatformMail
{
    public function __construct(public FastLaneRequest $request, public string $outcome, public ?string $reason = null) {}

    public function templateKey(): string
    {
        return "fast_lane.{$this->outcome}";
    }

    public function templateVars(): array
    {
        $domain = $this->request->domain ?? Domain::withTrashed()->find($this->request->domain_id);

        return [
            'user_name' => $this->request->user?->name,
            'domain' => $domain?->domain ?? '',
            'note' => $this->outcome === 'revoked' ? (string) $this->reason : (string) $this->request->review_note,
            'domain_url' => DashboardUrl::to('/domains/'.$this->request->domain_id),
        ];
    }
}
