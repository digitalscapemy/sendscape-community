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
        // How many more at the same volume cross the limit; null on legacy rows.
        public ?int $remaining = null,
        public string $window = '',
        // On probation the published limit pauses sending instead of opening a review.
        public bool $probation = false,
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
            'remaining' => $this->remaining !== null ? static::num($this->remaining) : '',
            'noun' => $this->metric === 'complaint'
                ? ($this->remaining === 1 ? 'spam complaint' : 'spam complaints')
                : ($this->remaining === 1 ? 'hard bounce' : 'hard bounces'),
            'window' => $this->window,
            'probation' => $this->probation ? '1' : '',
            'health_url' => DashboardUrl::to('/health'),
        ];
    }
}
