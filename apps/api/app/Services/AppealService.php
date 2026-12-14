<?php

namespace App\Services;

use App\Exceptions\AppealRefused;
use App\Mail\AppealDecided;
use App\Mail\AppealNeedsInfo;
use App\Mail\AppealReceived;
use App\Mail\AppealRepliedInternal;
use App\Mail\AppealSubmittedInternal;
use App\Models\AccountRestriction;
use App\Models\Appeal;
use App\Models\AppealMessage;
use App\Models\User;
use App\Observers\RestrictionObserver;
use App\Support\Brand;
use App\Support\RestrictionReasons;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Appeals: submit, talk, decide. Every rule (one open appeal per
 * restriction, the cooldown after a rejection, the attempt cap) lives here
 * so the customer controller, the operator controller and the tests all go
 * through the same door.
 */
class AppealService
{
    public function __construct(
        protected AccountHealth $health,
        protected PlatformMailer $mailer,
        protected SecurityLog $log,
    ) {}

    public function cooldownDays(): int
    {
        return (int) config('policies.appeals.cooldown_days', 7);
    }

    public function maxPerRestriction(): int
    {
        return (int) config('policies.appeals.max_per_restriction', 3);
    }

    /**
     * Why $account cannot appeal $restriction right now, or null when it can.
     *
     * @return array{code: string, message: string, retry_after?: string}|null
     */
    public function blockerFor(User $account, AccountRestriction $restriction): ?array
    {
        if ($restriction->user_id !== $account->id) {
            return ['code' => 'restriction_not_found', 'message' => 'That restriction does not belong to this account.'];
        }
        if (! $restriction->isOpen()) {
            return ['code' => 'restriction_lifted', 'message' => 'This restriction has already been lifted.'];
        }
        if (! RestrictionReasons::appealable($restriction)) {
            return ['code' => 'not_appealable', 'message' => 'This restriction cannot be appealed.'];
        }

        $appeals = Appeal::where('restriction_id', $restriction->id)->orderByDesc('id')->get();

        if ($appeals->contains(fn (Appeal $a) => $a->isOpen())) {
            return ['code' => 'appeal_open', 'message' => 'You already have an appeal under review for this restriction.'];
        }

        $counted = $appeals->where('status', '!=', Appeal::WITHDRAWN)->count();
        if ($counted >= $this->maxPerRestriction()) {
            return ['code' => 'appeal_limit', 'message' => 'You have used every appeal for this restriction. Contact '.Brand::supportEmail().' if your situation has changed.'];
        }

        $lastRejected = $appeals->firstWhere('status', Appeal::REJECTED);
        if ($lastRejected?->decided_at) {
            $retry = $lastRejected->decided_at->copy()->addDays($this->cooldownDays());
            if ($retry->isFuture()) {
                return [
                    'code' => 'appeal_cooldown',
                    'message' => 'Your last appeal was not approved. You can appeal again from '.$retry->format('j M Y').'.',
                    'retry_after' => $retry->toIso8601String(),
                ];
            }
        }

        return null;
    }

    /**
     * @param  array{cause: string, remediation?: array<int, string>, consent_evidence?: ?string}  $data
     */
    public function submit(User $account, User $actor, AccountRestriction $restriction, array $data): Appeal
    {
        return DB::transaction(function () use ($account, $actor, $restriction, $data) {
            // Serialise concurrent submissions for the same account.
            User::whereKey($account->id)->lockForUpdate()->first();

            if ($blocker = $this->blockerFor($account, $restriction->fresh())) {
                throw new AppealRefused($blocker['code'], $blocker['message']);
            }

            $appeal = new Appeal;
            $appeal->forceFill([
                'reference' => Appeal::newReference(),
                'user_id' => $account->id,
                'restriction_id' => $restriction->id,
                'submitted_by' => $actor->id,
                'status' => Appeal::PENDING,
                'cause' => $data['cause'],
                'remediation' => array_values($data['remediation'] ?? []),
                'consent_evidence' => $data['consent_evidence'] ?? null,
                'health_snapshot' => $this->health->snapshot($account),
            ])->save();

            $this->log->record('appeal.submitted', $account, ['reference' => $appeal->reference, 'restriction_id' => $restriction->id], $actor);

            DB::afterCommit(function () use ($account, $appeal) {
                $this->mailer->send($account, 'appeal.received', new AppealReceived($account, $appeal), 'appeal-received:'.$appeal->id);
                $this->mailer->sendToAddress(
                    $this->trustInbox(),
                    new AppealSubmittedInternal($appeal->load('user', 'restriction'), $this->health->report($account, false)['status']),
                );
            });

            return $appeal;
        });
    }

    /** A message on the thread. The customer's reply moves needs_info back to pending. */
    public function reply(Appeal $appeal, User $author, string $body, bool $fromOperator): AppealMessage
    {
        if (! $appeal->isOpen()) {
            throw new AppealRefused('appeal_closed', 'This appeal is closed.');
        }

        $msg = new AppealMessage;
        $msg->forceFill([
            'appeal_id' => $appeal->id,
            'author_id' => $author->id,
            'from_operator' => $fromOperator,
            'body' => $body,
        ])->save();

        if ($fromOperator) {
            $appeal->forceFill(['status' => Appeal::NEEDS_INFO])->save();
            $this->log->record('admin.appeal_info_requested', $appeal->user, ['reference' => $appeal->reference], $author);
            $this->mailer->send($appeal->user, 'appeal.needs_info', new AppealNeedsInfo($appeal->user, $appeal, $body), 'appeal-msg:'.$msg->id);
        } else {
            if ($appeal->status === Appeal::NEEDS_INFO) {
                $appeal->forceFill(['status' => Appeal::PENDING])->save();
            } else {
                $appeal->touch();
            }
            $this->log->record('appeal.replied', $appeal->user, ['reference' => $appeal->reference], $author);
            // The customer answered: tell the operator, or the appeal sits
            // waiting on a reply nobody saw.
            $this->mailer->sendToAddress($this->trustInbox(), new AppealRepliedInternal($appeal->loadMissing('user'), $body));
        }

        return $msg;
    }

    /** Where operator alerts about appeals go (config/mail.php trust_inbox). */
    protected function trustInbox(): string
    {
        return (string) (config('mail.trust_inbox') ?: config('mail.sales_inbox'));
    }

    public function withdraw(Appeal $appeal, User $actor): Appeal
    {
        if (! $appeal->isOpen()) {
            throw new AppealRefused('appeal_closed', 'This appeal is closed.');
        }

        $appeal->forceFill(['status' => Appeal::WITHDRAWN, 'decided_at' => now()])->save();
        $this->log->record('appeal.withdrawn', $appeal->user, ['reference' => $appeal->reference], $actor);

        return $appeal;
    }

    /**
     * Approve: lift the restriction the appeal is about, optionally with a
     * probation period (a lower daily cap for N days).
     *
     * @param  array{daily_limit: int, days: int}|null  $probation
     */
    public function approve(Appeal $appeal, User $operator, ?string $reason, ?array $probation = null): Appeal
    {
        if (! $appeal->isOpen()) {
            throw new AppealRefused('appeal_closed', 'This appeal has already been decided.');
        }

        DB::transaction(function () use ($appeal, $operator, $reason, $probation) {
            $user = User::whereKey($appeal->user_id)->lockForUpdate()->firstOrFail();
            $restriction = $appeal->restriction;

            $probationRecord = null;
            if ($probation) {
                $until = now()->addDays($probation['days']);
                $user->forceFill([
                    'probation_daily_limit' => $probation['daily_limit'],
                    'probation_until' => $until,
                ]);
                $probationRecord = ['daily_limit' => $probation['daily_limit'], 'days' => $probation['days'], 'until' => $until->toIso8601String()];
            }

            if ($restriction?->isOpen()) {
                $user->forceFill($restriction->type === AccountRestriction::SUSPEND
                    ? User::unsuspendAttributes()
                    : User::unpauseAttributes());
            }

            // notify: false - AppealDecided below already says sending is back.
            RestrictionObserver::liftingBecause("Appeal {$appeal->reference} approved", fn () => $user->save(), notify: false);

            $appeal->forceFill([
                'status' => Appeal::APPROVED,
                'decision_reason' => $reason,
                'decided_by' => $operator->id,
                'decided_at' => now(),
                'probation' => $probationRecord,
            ])->save();

            $this->log->record('admin.appeal_approved', $user, ['reference' => $appeal->reference, 'probation' => $probationRecord], $operator);
        });

        $appeal->refresh();
        $this->mailer->send($appeal->user, 'appeal.decided', new AppealDecided($appeal->user, $appeal), 'appeal-decided:'.$appeal->id);

        return $appeal;
    }

    public function reject(Appeal $appeal, User $operator, string $reason): Appeal
    {
        if (! $appeal->isOpen()) {
            throw new AppealRefused('appeal_closed', 'This appeal has already been decided.');
        }

        $appeal->forceFill([
            'status' => Appeal::REJECTED,
            'decision_reason' => $reason,
            'decided_by' => $operator->id,
            'decided_at' => now(),
        ])->save();

        $this->log->record('admin.appeal_rejected', $appeal->user, ['reference' => $appeal->reference], $operator);

        $this->mailer->send($appeal->user, 'appeal.decided', new AppealDecided($appeal->user, $appeal, $this->retryAfter($appeal)), 'appeal-decided:'.$appeal->id);

        return $appeal;
    }

    /** When the customer may try again after this rejection, or null when out of attempts. */
    protected function retryAfter(Appeal $appeal): ?CarbonInterface
    {
        $used = Appeal::where('restriction_id', $appeal->restriction_id)->where('status', '!=', Appeal::WITHDRAWN)->count();

        return $used < $this->maxPerRestriction() ? now()->addDays($this->cooldownDays()) : null;
    }
}
