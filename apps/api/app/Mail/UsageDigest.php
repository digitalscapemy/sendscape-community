<?php

namespace App\Mail;

use App\Models\User;
use App\Services\SuppressionService;
use App\Support\DashboardUrl;
use Illuminate\Support\Carbon;

class UsageDigest extends PlatformMail
{
    /** @param array<string, mixed> $stats */
    // NOT $from/$to: Mailable already declares an untyped $from (the sender
    // address list), and redeclaring it with a type is a fatal error.
    public function __construct(
        public User $user,
        public Carbon $periodStart,
        public Carbon $periodEnd,
        public array $stats,
    ) {}

    public function templateKey(): string
    {
        return 'digest.monthly_usage';
    }

    /**
     * The period bounds are calendar dates of a billing window, derived in app
     * time - not instants. Re-rendering them in the reader's zone would shift
     * them by a day, so they are deliberately NOT put through formatForUser().
     */
    public function templateVars(): array
    {
        $pct = fn ($rate) => number_format((float) $rate * 100, 2).'%';
        $s = $this->stats;

        return [
            'user_name' => $this->user->name,
            'period_month' => $this->periodStart->format('M Y'),
            'period_label' => $this->periodStart->format('d M').' - '.$this->periodEnd->copy()->subDay()->format('d M Y'),
            'sent' => self::num($s['sent'] ?? 0),
            'delivered' => self::num($s['delivered'] ?? 0),
            'delivery_rate' => $pct($s['delivery_rate'] ?? 0),
            'bounced' => self::num($s['bounced'] ?? 0),
            'bounce_rate' => $pct($s['bounce_rate'] ?? 0),
            'complained' => self::num($s['complained'] ?? 0),
            'complaint_rate' => $pct($s['complaint_rate'] ?? 0),
            'top_domain' => $s['top_domain'] ?? '',
            'quota_used' => self::num($s['quota_used'] ?? 0),
            'quota_limit' => self::num($s['quota_limit'] ?? 0),
            // Half the published limits - the same line the warning email uses.
            'high_rates' => (($s['bounce_rate'] ?? 0) > SuppressionService::BOUNCE_RATE_LIMIT / 2
                || ($s['complaint_rate'] ?? 0) > SuppressionService::COMPLAINT_RATE_LIMIT / 2) ? '1' : '',
            'overview_url' => DashboardUrl::to(),
        ];
    }
}
