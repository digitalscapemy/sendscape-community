<?php

namespace App\Mail;

use App\Models\User;
use App\Support\DashboardUrl;

/**
 * One Mailable for the three quota states rather than three near-identical
 * classes - they differ only in a heading, a sentence and a subject line.
 *
 * $state: warning | month_exhausted | day_exhausted
 */
class QuotaAlert extends PlatformMail
{
    public function __construct(
        public User $user,
        public string $state,
        public int $used,
        public int $limit,
    ) {}

    public function templateKey(): string
    {
        return match ($this->state) {
            'warning' => 'quota.warning',
            'month_exhausted' => 'quota.month_exhausted',
            'day_exhausted' => 'quota.day_exhausted',
        };
    }

    public function templateVars(): array
    {
        return [
            'user_name' => $this->user->name,
            'used' => self::num($this->used),
            'limit' => self::num($this->limit),
            'usage_url' => DashboardUrl::to((string) config('quota.usage_path', '')),
            // Older name for the same link; templates edited before the rename use it.
            'billing_url' => DashboardUrl::to((string) config('quota.usage_path', '')),
        ];
    }
}
