<?php

namespace App\Observers;

use App\Mail\AccountPaused;
use App\Mail\AccountResumed;
use App\Mail\AccountSuspended;
use App\Models\AccountRestriction;
use App\Models\Broadcast;
use App\Models\User;
use App\Services\AccountHealth;
use App\Services\PlatformMailer;
use App\Services\SuspendedDomainRelease;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The ONE place a pause or suspension is recorded and announced.
 *
 * Every rail that stops an account (reputation kill switch, anti-phishing,
 * SES tenant pause, operator pause/suspend, the abuse scan, the blocked-
 * domain bulk suspend) ends in a save of users.is_paused / suspended_at.
 * Watching that transition here means none of them can forget to open a
 * restriction row or to email the customer the reason and the appeal link -
 * a new rail added later is covered without touching it.
 *
 * Never throws: recording a restriction must not be able to undo the
 * restriction itself.
 */
class RestrictionObserver
{
    /** Set by the code that lifts a restriction, read when the row is closed. */
    protected static ?string $liftReason = null;

    /** False while a caller that mails the customer itself lifts a restriction. */
    protected static bool $notifyLift = true;

    /**
     * Run $fn with a lift reason recorded on any restriction it closes.
     * $notify false = the caller tells the customer itself (an approved
     * appeal sends AppealDecided), so no "sending restored" mail on top.
     */
    public static function liftingBecause(string $reason, callable $fn, bool $notify = true): mixed
    {
        static::$liftReason = $reason;
        static::$notifyLift = $notify;
        try {
            return $fn();
        } finally {
            static::$liftReason = null;
            static::$notifyLift = true;
        }
    }

    public function updated(User $user): void
    {
        try {
            if ($user->wasChanged('is_paused')) {
                $user->is_paused ? $this->open($user, AccountRestriction::PAUSE) : $this->close($user, AccountRestriction::PAUSE);
            }

            if ($user->wasChanged('suspended_at')) {
                $user->suspended_at !== null ? $this->open($user, AccountRestriction::SUSPEND) : $this->close($user, AccountRestriction::SUSPEND);
            }
        } catch (Throwable $e) {
            report($e);
            Log::error('restriction not recorded', ['user' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    protected function open(User $user, string $type): void
    {
        $pause = $type === AccountRestriction::PAUSE;
        // A suspension's category (App\Support\SuspensionCategories); 'manual'
        // for one written without a category.
        $source = $pause ? $user->paused_source : ($user->suspended_source ?: 'manual');

        // Deleting an account pauses the tombstone; that is not a restriction
        // anyone appeals, and a purged account has no address to mail.
        if ($source === 'account_deleted' || $user->isPurged()) {
            return;
        }

        // A pause supersedes an open review: the decision it was waiting for
        // has been made. Closing it also restarts the evidence clock
        // (SuppressionService::evidenceSince) from here.
        if ($pause) {
            AccountRestriction::where('user_id', $user->id)
                ->where('type', AccountRestriction::REVIEW)
                ->whereNull('lifted_at')
                ->update(['lifted_at' => now(), 'lifted_by' => auth()->id(), 'lift_reason' => 'Escalated to a pause', 'updated_at' => now()]);
        }

        $restriction = new AccountRestriction;
        $restriction->forceFill([
            'user_id' => $user->id,
            'type' => $type,
            'source' => $source,
            'reason' => $pause ? $user->paused_reason : $user->suspended_reason,
            'details' => $pause ? $user->paused_details : $user->suspended_details,
            'health_snapshot' => $this->snapshot($user),
            'started_at' => ($pause ? $user->paused_at : $user->suspended_at) ?? now(),
        ])->save();

        app(PlatformMailer::class)->send(
            $user,
            $pause ? 'account.paused' : 'account.suspended',
            $pause ? new AccountPaused($user, $restriction) : new AccountSuspended($user, $restriction),
            'restriction:'.$restriction->id,
        );
    }

    protected function close(User $user, string $type): void
    {
        $closed = AccountRestriction::where('user_id', $user->id)
            ->where('type', $type)
            ->whereNull('lifted_at')
            ->get()
            ->each(function (AccountRestriction $r) {
                $r->forceFill([
                    'lifted_at' => now(),
                    'lifted_by' => auth()->id(),
                    'lift_reason' => static::$liftReason ? mb_substr(static::$liftReason, 0, 255) : null,
                ])->save();
            });

        // Suspension lifted: undo the blocks domains:release-suspended put on
        // this account's domains, so they can be verified again. Never throws.
        if ($type === AccountRestriction::SUSPEND && $user->suspended_at === null && ! $user->isPurged()) {
            app(SuspendedDomainRelease::class)->reinstated($user);
        }

        if ($type === AccountRestriction::PAUSE && static::$notifyLift && ! $user->isPurged() && $user->suspended_at === null) {
            $this->announceResumed($user, $closed->sortByDesc('started_at')->first());
        }
    }

    /**
     * Tell the customer sending is back, and how many broadcasts the pause
     * stopped for good (SendBroadcastChunk fails them; they never resume).
     */
    protected function announceResumed(User $user, ?AccountRestriction $restriction): void
    {
        $stopped = 0;
        if ($restriction) {
            $stopped = Broadcast::where('user_id', $user->id)
                ->where('status', 'failed')
                ->where('error', 'like', 'Sending stopped:%')
                ->where('updated_at', '>=', $restriction->started_at)
                ->count();
        }

        app(PlatformMailer::class)->send(
            $user,
            'account.resumed',
            new AccountResumed($user, $stopped),
            // One mail per lifted pause; a legacy pause with no row is not deduped.
            $restriction ? 'restriction-lifted:'.$restriction->id : null,
        );
    }

    protected function snapshot(User $user): ?array
    {
        try {
            return app(AccountHealth::class)->snapshot($user);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
