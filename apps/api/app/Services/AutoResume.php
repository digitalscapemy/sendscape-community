<?php

namespace App\Services;

use App\Models\AccountRestriction;
use App\Models\Appeal;
use App\Models\SendLogEvent;
use App\Models\User;
use App\Observers\RestrictionObserver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Time-based way back from a mild reputation pause (owner policy 2026-11-20,
 * built 2026-12-08):
 *
 *  - Strikes 1-3: a PAID account paused by a mild rule (SelfResume::MILD_RULES)
 *    resumes by itself 24 hours after the pause, or after the last complaint
 *    that arrived during the pause, whichever is later. A complaint during
 *    the pause therefore pushes the resume another 24 hours out. The
 *    self-resume button stays as a faster way back.
 *  - Every resume (automatic or self-service) starts a 7-day probation: the
 *    daily cap drops to 25% of the account's own limit (at least 100), and the
 *    REVIEW limits act as pause limits (SuppressionService).
 *  - Strike 4 inside one streak suspends the account instead of pausing it
 *    (SuppressionService::pause). A streak ends after 30 consecutive days
 *    without a reputation pause, counted from pause start to pause start.
 *
 * Never automatic: free accounts (self-resume and appeal only), phishing
 * (complaint_after_flag), the severe rules, abuse, an AWS tenant pause and
 * an operator's manual pause. All of those are outside MILD_RULES or outside
 * the `reputation` source.
 */
class AutoResume
{
    public const AFTER_HOURS = 24;

    public const MAX_STRIKES = 3;

    public const CLEAN_DAYS = 30;

    public const PROBATION_DAYS = 7;

    public const PROBATION_SHARE = 0.25;

    public const PROBATION_MIN_DAILY = 100;

    public const EVENT = 'account.auto_resumed';

    public function __construct(protected SecurityLog $log, protected AppealService $appeals) {}

    /**
     * How many reputation pauses are in the streak that is running at $at,
     * counting any pause that started at $at itself. Walking back from $at,
     * the streak stops at the first gap of more than CLEAN_DAYS.
     */
    public static function strikes(User $user, ?Carbon $at = null): int
    {
        $at ??= now();
        $starts = AccountRestriction::where('user_id', $user->id)
            ->where('type', AccountRestriction::PAUSE)
            ->where('source', 'reputation')
            ->where('started_at', '<=', $at)
            ->orderByDesc('started_at')
            ->pluck('started_at');

        $count = 0;
        $prev = $at->copy();
        foreach ($starts as $start) {
            $start = Carbon::parse($start);
            if ($start->lt($prev->copy()->subDays(self::CLEAN_DAYS))) {
                break;
            }
            $count++;
            $prev = $start;
        }

        return $count;
    }

    /** Paid = any paid plan, transactional or marketing (same test as FastLane). */
    public static function paid(User $user): bool
    {
        return ($user->plan ?? 'free') !== 'free' || ($user->marketing_plan ?? 'free') !== 'free';
    }

    /**
     * Whether this pause is the kind that lifts by itself: paid account,
     * mild reputation rule, at most MAX_STRIKES in the streak.
     */
    public function applies(User $user): bool
    {
        return $user->is_paused
            && ! $user->isSuspended()
            && $user->paused_source === 'reputation'
            && in_array($user->paused_details['rule'] ?? null, SelfResume::MILD_RULES, true)
            && self::paid($user)
            && self::strikes($user, $user->paused_at ? Carbon::parse($user->paused_at) : null) <= self::MAX_STRIKES;
    }

    /**
     * When the pause lifts: AFTER_HOURS after the pause, or after the latest
     * complaint that ARRIVED while it was on (late complaints on old sends
     * are still recorded during a pause). Null when it never lifts by itself.
     */
    public function resumesAt(User $user): ?Carbon
    {
        if (! $this->applies($user) || ! $user->paused_at) {
            return null;
        }

        $pausedAt = Carbon::parse($user->paused_at);
        $lastComplaint = SendLogEvent::where('user_id', $user->id)
            ->where('type', 'complained')
            ->where('created_at', '>', $pausedAt)
            ->max('created_at');

        $from = $lastComplaint ? Carbon::parse($lastComplaint)->max($pausedAt) : $pausedAt;

        return $from->copy()->addHours(self::AFTER_HOURS);
    }

    /** Lift every pause that is due. Returns how many were lifted. */
    public function run(): int
    {
        $lifted = 0;

        User::where('is_paused', true)
            ->whereNull('suspended_at')
            ->where('paused_source', 'reputation')
            ->where('paused_at', '<=', now()->subHours(self::AFTER_HOURS))
            ->orderBy('id')
            ->each(function (User $user) use (&$lifted) {
                $at = $this->resumesAt($user);
                if ($at === null || $at->isFuture()) {
                    return;
                }

                // Re-read under a lock: the customer may be pressing
                // self-resume, or an operator lifting it, at this moment.
                $done = DB::transaction(function () use ($user) {
                    $fresh = User::whereKey($user->id)->lockForUpdate()->first();
                    // Everything is decided again under the lock: a new pause,
                    // a complaint that arrived since, or a lift by someone else
                    // between the scan and here must win.
                    if (! $fresh || ! $this->applies($fresh)
                        || (string) $fresh->paused_at !== (string) $user->paused_at) {
                        return false;
                    }
                    $at = $this->resumesAt($fresh);
                    if ($at === null || $at->isFuture()) {
                        return false;
                    }
                    $this->resume($fresh);

                    return true;
                });

                $lifted += $done ? 1 : 0;
            });

        return $lifted;
    }

    protected function resume(User $user): void
    {
        $restriction = AccountRestriction::where('user_id', $user->id)
            ->where('type', AccountRestriction::PAUSE)->whereNull('lifted_at')->latest('id')->first();
        $strikes = self::strikes($user, Carbon::parse($user->paused_at));

        // One save: the "sending restored" mail RestrictionObserver sends on
        // this transition reads the probation it carries.
        RestrictionObserver::liftingBecause(
            'Resumed automatically after '.self::AFTER_HOURS.' hours without new complaints',
            fn () => $user->forceFill(User::unpauseAttributes() + self::probationAttributes($user))->save(),
        );

        if ($restriction) {
            Appeal::where('restriction_id', $restriction->id)->whereIn('status', Appeal::OPEN)->get()
                ->each(fn (Appeal $a) => $this->appeals->withdraw($a, $user));
        }

        $this->log->record(self::EVENT, $user, [
            'rule' => $restriction?->details['rule'] ?? null,
            'restriction_id' => $restriction?->id,
            'strike' => $strikes,
        ], null);
    }

    /**
     * The probation every resume starts. Never loosens a probation already
     * running (an operator's stricter cap or longer end date wins).
     *
     * @return array{probation_daily_limit: int, probation_until: Carbon}
     */
    public static function probationAttributes(User $user): array
    {
        $cap = max(self::PROBATION_MIN_DAILY, (int) floor($user->daily_limit * self::PROBATION_SHARE));
        $until = now()->addDays(self::PROBATION_DAYS);

        if ($user->onProbation()) {
            $cap = min($cap, (int) $user->probation_daily_limit);
            $until = $until->max($user->probation_until);
        }

        return ['probation_daily_limit' => $cap, 'probation_until' => $until];
    }
}
