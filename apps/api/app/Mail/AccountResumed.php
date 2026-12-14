<?php

namespace App\Mail;

use App\Models\User;
use App\Services\AutoResume;
use App\Support\DashboardUrl;

/**
 * Sending is back on. The twin of AccountPaused: the customer was told their
 * sending stopped, so they must also be told it started again - otherwise
 * they sit waiting on an appeal that was already granted, or never notice.
 *
 * Sent from RestrictionObserver when a pause is lifted, except when an
 * approved appeal lifted it (AppealDecided already says so).
 *
 * Broadcasts that were fanning out when the pause began were stopped for
 * good (SendBroadcastChunk marks them failed) - they do NOT resume on their
 * own, so the mail says how many and where to find them.
 */
class AccountResumed extends PlatformMail
{
    public function __construct(public User $user, public int $stoppedBroadcasts = 0) {}

    public function templateKey(): string
    {
        return 'account.resumed';
    }

    public function templateVars(): array
    {
        return [
            'user_name' => $this->user->name,
            'stopped_broadcasts' => $this->stoppedBroadcasts > 0 ? static::num($this->stoppedBroadcasts) : '',
            'overview_url' => DashboardUrl::to(),
            'broadcasts_url' => DashboardUrl::to('/broadcasts'),
            'health_url' => DashboardUrl::to('/health'),
        ] + $this->probationVars();
    }

    /**
     * The probation every resume starts (AutoResume) and the chances left
     * before a suspension. Empty strings when there is no probation.
     *
     * @return array<string, string>
     */
    protected function probationVars(): array
    {
        if (! $this->user->onProbation()) {
            return ['probation_until' => '', 'probation_daily_limit' => '', 'chances_left' => ''];
        }

        return [
            'probation_until' => $this->user->probation_until->format('j M Y'),
            'probation_daily_limit' => static::num((int) $this->user->probation_daily_limit),
            'chances_left' => (string) max(0, AutoResume::MAX_STRIKES - AutoResume::strikes($this->user)),
        ];
    }
}
