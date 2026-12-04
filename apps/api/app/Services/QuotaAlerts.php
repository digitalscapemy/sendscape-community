<?php

namespace App\Services;

use App\Exceptions\SendRejected;
use App\Mail\QuotaAlert;
use App\Models\QuotaCounter;
use App\Models\User;

/**
 * Quota emails, kept out of SendCore's body so the send pipeline stays
 * readable and out of QuotaCounter entirely.
 *
 * NOTHING here may run inside QuotaCounter::reserve(). That method holds a
 * lockForUpdate on the user and counter rows for the duration of its
 * transaction, and it is the hottest path in the product - queueing mail from
 * inside it would stretch the lock window on every single send.
 */
class QuotaAlerts
{
    public function __construct(protected PlatformMailer $mailer) {}

    /**
     * Called after a send has been reserved and accepted. Fires once per
     * billing period, the moment usage first crosses the threshold.
     */
    public function afterSend(User $user): void
    {
        $threshold = (float) config('notifications.quota_warning_at', 0.8);
        $limit = $user->effectiveMonthlyLimit();

        if ($limit <= 0) {
            return;
        }

        $used = QuotaCounter::currentMonthCount($user);

        if ($used < (int) ceil($limit * $threshold)) {
            return;
        }

        // Exhaustion has its own, louder email - do not send both.
        if ($used >= $limit) {
            return;
        }

        $this->mailer->send(
            $user,
            'quota.month.warning',
            new QuotaAlert($user, 'warning', $used, $limit),
            QuotaCounter::monthKey($user),
        );
    }

    /**
     * Called from SendCore's rejection catch. A no-op for every reason other
     * than a quota refusal, so the caller does not have to branch.
     */
    public function afterRejection(User $user, SendRejected $e): void
    {
        if ($e->reason !== 'quota_exceeded') {
            return;
        }

        if ($e->period === 'daily') {
            $this->mailer->send(
                $user,
                'quota.day.exhausted',
                new QuotaAlert($user, 'day_exhausted', $user->effectiveDailyLimit(), $user->effectiveDailyLimit()),
                QuotaCounter::dayKey(null, $user),
            );

            return;
        }

        $this->mailer->send(
            $user,
            'quota.month.exhausted',
            new QuotaAlert($user, 'month_exhausted', $user->effectiveMonthlyLimit(), $user->effectiveMonthlyLimit()),
            QuotaCounter::monthKey($user),
        );
    }
}
