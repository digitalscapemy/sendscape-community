<?php

namespace App\Services;

use App\Models\AccountRestriction;
use App\Models\Appeal;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Observers\RestrictionObserver;
use Illuminate\Support\Carbon;

/**
 * One self-service way back from a MILD automatic pause (2026-11-16).
 *
 * A customer paused by an ordinary rate rule (bounce or complaint rate over
 * the AWS limit on real volume) may resume sending themselves after
 * confirming they cleaned their list - once per COOLDOWN_DAYS. Anything more
 * serious still needs an appeal: a complaint after a phishing flag, the
 * severe complaint rule, abuse detection, an AWS tenant pause, a manual pause
 * by an operator, or a second pause inside the cooldown.
 *
 * Resuming lifts the pause, which restarts the evidence clock
 * (SuppressionService::evidenceSince): the old bounces/complaints never count
 * again, and new ones over the limit pause the account again.
 */
class SelfResume
{
    public const COOLDOWN_DAYS = 30;

    public const EVENT = 'account.self_resumed';

    /**
     * Rules mild enough to resume from. `window_bounce_rate_pause` (5%+ hard
     * bounces with 10+ in 24h, owner decision 2026-12-05) is usually one old
     * list imported once; its severe twin (10%+ with 20+) still needs an
     * appeal - that rate means a bought or scraped list.
     */
    public const MILD_RULES = [
        'window_complaint_rate', 'lifetime_complaint_rate',
        'window_bounce_rate', 'lifetime_bounce_rate',
        'window_bounce_rate_pause',
    ];

    public function __construct(protected SecurityLog $log, protected AppealService $appeals) {}

    /**
     * @return array{eligible: bool, reason: ?string, available_at: ?string, cooldown_days: int}
     */
    public function eligibility(User $user): array
    {
        $no = fn (string $reason, ?Carbon $at = null) => [
            'eligible' => false, 'reason' => $reason, 'available_at' => $at?->toIso8601String(), 'cooldown_days' => self::COOLDOWN_DAYS,
        ];

        if (! $user->is_paused || $user->isSuspended()) {
            return $no('not_paused');
        }

        if ($user->paused_source !== 'reputation' || ! in_array($user->paused_details['rule'] ?? null, self::MILD_RULES, true)) {
            return $no('needs_review');
        }

        $last = SecurityEvent::where('user_id', $user->id)->where('event', self::EVENT)
            ->where('created_at', '>=', now()->subDays(self::COOLDOWN_DAYS))->latest('id')->first();
        if ($last) {
            return $no('used_recently', $last->created_at->copy()->addDays(self::COOLDOWN_DAYS));
        }

        return ['eligible' => true, 'reason' => null, 'available_at' => null, 'cooldown_days' => self::COOLDOWN_DAYS];
    }

    /** Lifts the pause. Caller has checked eligibility. */
    public function resume(User $user, User $actor): void
    {
        $restriction = AccountRestriction::where('user_id', $user->id)
            ->where('type', AccountRestriction::PAUSE)->whereNull('lifted_at')->latest('id')->first();
        $rule = $user->paused_details['rule'] ?? null;

        // notify: false - they pressed the button; no "sending restored" email.
        RestrictionObserver::liftingBecause(
            'Resumed by the customer after cleaning their list',
            // Every resume starts probation (AutoResume, 2026-12-08).
            fn () => $user->forceFill(User::unpauseAttributes() + AutoResume::probationAttributes($user))->save(),
            notify: false,
        );

        // An appeal waiting on this pause has nothing left to decide.
        if ($restriction) {
            Appeal::where('restriction_id', $restriction->id)->whereIn('status', Appeal::OPEN)->get()
                ->each(fn (Appeal $a) => $this->appeals->withdraw($a, $actor));
        }

        $this->log->record(self::EVENT, $user, ['rule' => $rule, 'restriction_id' => $restriction?->id], $actor);
    }
}
