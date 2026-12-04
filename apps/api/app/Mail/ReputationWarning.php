<?php

namespace App\Mail;

use App\Models\User;
use App\Support\DashboardUrl;

/**
 * Fired at half the AWS limit, so the customer hears about it BEFORE
 * SuppressionService pulls the kill switch on them.
 */
class ReputationWarning extends PlatformMail
{
    public function __construct(
        public User $user,
        public string $metric,
        public float $rate,
        public float $limit,
    ) {}

    public function templateKey(): string
    {
        return 'reputation.warning';
    }

    public function templateVars(): array
    {
        return [
            'user_name' => $this->user->name,
            'metric' => $this->metric,
            'rate_percent' => (string) round($this->rate * 100, 2),
            'limit_percent' => (string) round($this->limit * 100, 2),
            'overview_url' => DashboardUrl::to(),
        ];
    }
}
