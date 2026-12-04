<?php

namespace App\Mail;

use App\Models\WebhookEndpoint;
use App\Support\DashboardUrl;

class WebhookEndpointDisabled extends PlatformMail
{
    public function __construct(public WebhookEndpoint $endpoint) {}

    public function templateKey(): string
    {
        return 'webhooks.endpoint_disabled';
    }

    public function templateVars(): array
    {
        return [
            'user_name' => $this->endpoint->user?->name,
            'endpoint_url' => $this->endpoint->url,
            'failures' => WebhookEndpoint::DISABLE_AFTER_FAILURES,
            'webhooks_url' => DashboardUrl::to('/webhooks'),
        ];
    }
}
