<?php

namespace App\Services;

use App\Mail\FastLaneDecision;
use App\Models\AccountRestriction;
use App\Models\Domain;
use App\Models\FastLaneRequest;
use App\Models\SendLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Fast lane, per sending domain (owner decision 2026-12-06). A domain with
 * domains.fast_lane_at set sends as fast as the region allows: API/SMTP mail
 * is accepted at once and delivered by the fastlane workers, and it skips
 * the broadcast waves, the bulk guard and new-account pacing. The SES region
 * rate and the plan quota still apply - nothing can go faster than those.
 *
 * Customers on a paid plan request it with evidence (use case, volume, how
 * the list was collected, unsubscribe, a sample); an operator approves or
 * rejects. It is revoked automatically when the account goes under review or
 * is paused, and when the domain changes hands.
 */
class FastLane
{
    /** Window and limits of the "healthy reputation" requirement. */
    public const HEALTH_DAYS = 30;

    public const HEALTH_MIN_SENT = 100;

    public const HEALTH_MAX_BOUNCE_RATE = 0.02;

    public const HEALTH_MAX_COMPLAINT_RATE = 0.0005;

    /**
     * Why this account cannot request fast lane for this domain right now;
     * empty = it can.
     *
     * @return list<string>
     */
    public function blockers(User $user, Domain $domain): array
    {
        $why = [];

        if ($domain->fast_lane_at !== null) {
            $why[] = 'This domain already has fast lane.';
        }
        if (FastLaneRequest::where('domain_id', $domain->id)->where('status', 'pending')->exists()) {
            $why[] = 'A request for this domain is already waiting for review.';
        }
        if (($user->plan ?? 'free') === 'free' && ($user->marketing_plan ?? 'free') === 'free') {
            $why[] = 'Fast lane is available on paid plans.';
        }
        if ($domain->verification_status !== 'verified' || ! $domain->sending_enabled) {
            $why[] = 'The domain must be verified and able to send.';
        }
        if ($user->email_verified_at === null) {
            $why[] = 'Verify your account email first.';
        }
        if ($user->is_paused) {
            $why[] = 'Sending is paused on this account.';
        }
        if (AccountRestriction::where('user_id', $user->id)->where('type', AccountRestriction::REVIEW)->whereNull('lifted_at')->exists()) {
            $why[] = 'Your account is under review.';
        }
        if ($reason = $this->unhealthy($user)) {
            $why[] = $reason;
        }

        return $why;
    }

    /** @param  array<string, mixed>  $data  validated request fields */
    public function submit(User $user, Domain $domain, array $data): FastLaneRequest
    {
        $request = FastLaneRequest::create(['user_id' => $user->id, 'domain_id' => $domain->id, 'status' => 'pending'] + $data);

        Log::warning('Fast lane requested', ['request' => $request->id, 'user' => $user->id, 'domain' => $domain->domain, 'use_case' => $data['use_case'], 'daily_volume' => $data['daily_volume']]);
        app(SecurityLog::class)->record('domain.fast_lane_requested', $user, ['domain' => $domain->domain, 'request_id' => $request->id]);

        return $request;
    }

    public function withdraw(FastLaneRequest $request): void
    {
        FastLaneRequest::whereKey($request->id)->where('status', 'pending')->update(['status' => 'withdrawn', 'updated_at' => now()]);
    }

    public function approve(FastLaneRequest $request, User $operator, ?string $note): bool
    {
        // Things may have changed since the customer asked: the domain moved
        // or went away, or the account was restricted. Approving then would
        // grant fast lane to someone it was never reviewed for.
        if ($stale = $this->staleReason($request)) {
            FastLaneRequest::whereKey($request->id)->where('status', 'pending')
                ->update(['status' => 'withdrawn', 'review_note' => $stale, 'updated_at' => now()]);

            return false;
        }

        $won = DB::transaction(function () use ($request, $operator, $note) {
            $won = FastLaneRequest::whereKey($request->id)->where('status', 'pending')->update([
                'status' => 'approved', 'reviewer_id' => $operator->id, 'review_note' => $note,
                'reviewed_at' => now(), 'updated_at' => now(),
            ]);
            if ($won) {
                Domain::whereKey($request->domain_id)->update(['fast_lane_at' => now()]);
            }

            return (bool) $won;
        });

        if ($won) {
            $request->refresh();
            app(SecurityLog::class)->record('admin.fast_lane_approved', $request->user, ['domain' => $request->domain?->domain, 'request_id' => $request->id], $operator);
            $this->mail($request, 'approved');
        }

        return $won;
    }

    public function reject(FastLaneRequest $request, User $operator, string $note): bool
    {
        $won = FastLaneRequest::whereKey($request->id)->where('status', 'pending')->update([
            'status' => 'rejected', 'reviewer_id' => $operator->id, 'review_note' => $note,
            'reviewed_at' => now(), 'updated_at' => now(),
        ]);

        if ($won) {
            $request->refresh();
            app(SecurityLog::class)->record('admin.fast_lane_rejected', $request->user, ['domain' => $request->domain?->domain, 'request_id' => $request->id], $operator);
            $this->mail($request, 'rejected');
        }

        return (bool) $won;
    }

    /** Operator grant without a request (superadmin > user > domains). */
    public function grant(Domain $domain, User $operator): void
    {
        if ($domain->fast_lane_at !== null) {
            return;
        }

        $domain->forceFill(['fast_lane_at' => now()])->save();
        app(SecurityLog::class)->record('admin.fast_lane_granted', $domain->user, ['domain' => $domain->domain], $operator);
    }

    /**
     * Take fast lane off a domain. $mail: tell the customer. Only an
     * operator switch-off mails (owner decision 2026-12-07): an automatic one
     * rides on a pause/suspension that has its own email, or on a review
     * where sending carries on - a "fast lane is off" email there reads like
     * a ban. The domain page still shows fast lane off.
     */
    public function revoke(Domain $domain, string $reason, ?User $operator = null, bool $mail = true): bool
    {
        // withTrashed: a soft-deleted row can still carry the stamp (removed
        // before remove() cleared it) and would bring it back on restore.
        $won = Domain::withTrashed()->whereKey($domain->id)->whereNotNull('fast_lane_at')->update(['fast_lane_at' => null]);
        if (! $won) {
            return false;
        }
        $domain->fast_lane_at = null;

        $request = FastLaneRequest::where('domain_id', $domain->id)->where('status', 'approved')->latest('id')->first();
        if ($request) {
            $request->forceFill(['status' => 'revoked', 'revoked_at' => now(), 'revoke_reason' => mb_substr($reason, 0, 255)])->save();
        }

        Log::warning('Fast lane revoked', ['domain' => $domain->domain, 'user' => $domain->user_id, 'reason' => $reason]);
        app(SecurityLog::class)->record($operator ? 'admin.fast_lane_revoked' : 'domain.fast_lane_revoked', $domain->user, ['domain' => $domain->domain, 'reason' => $reason], $operator);

        if ($mail && $domain->user) {
            $this->mail($request ?? new FastLaneRequest(['domain_id' => $domain->id, 'user_id' => $domain->user_id]), 'revoked', $reason);
        }

        return true;
    }

    /**
     * Every fast-lane domain of the account (review opened, account paused or
     * suspended). Silent: see revoke().
     */
    public function revokeAllFor(User $user, string $reason): int
    {
        // A request still waiting is no longer valid either.
        FastLaneRequest::where('user_id', $user->id)->where('status', 'pending')
            ->update(['status' => 'withdrawn', 'review_note' => $reason, 'updated_at' => now()]);

        $count = 0;
        Domain::withTrashed()->where('user_id', $user->id)->whereNotNull('fast_lane_at')->get()
            ->each(function (Domain $d) use ($reason, &$count) {
                $count += (int) $this->revoke($d, $reason, mail: false);
            });

        return $count;
    }

    /** Why a pending request can no longer be approved, or null. */
    protected function staleReason(FastLaneRequest $request): ?string
    {
        $domain = Domain::withTrashed()->find($request->domain_id);
        $user = User::find($request->user_id);

        if (! $domain || $domain->trashed() || ! $user || $domain->user_id !== $request->user_id) {
            return 'The domain is no longer on this account.';
        }
        if ($user->is_paused || $user->isSuspended()) {
            return 'Sending is paused or the account is suspended.';
        }
        if (AccountRestriction::where('user_id', $user->id)->whereNull('lifted_at')->exists()) {
            return 'The account is under review or restricted.';
        }

        return null;
    }

    /** A reason the last HEALTH_DAYS of real mail rule this account out, or null. */
    protected function unhealthy(User $user): ?string
    {
        $q = fn () => SendLog::where('user_id', $user->id)->notSandbox()->sent()
            ->where('created_at', '>=', now()->subDays(self::HEALTH_DAYS));
        $sent = $q()->count();
        if ($sent < self::HEALTH_MIN_SENT) {
            return null;
        }

        $bounce = $q()->hardBounced()->count() / $sent;
        $complaint = $q()->where('status', 'complained')->count() / $sent;

        if ($bounce > self::HEALTH_MAX_BOUNCE_RATE || $complaint > self::HEALTH_MAX_COMPLAINT_RATE) {
            return sprintf(
                'Your last %d days of sending are above the limits (hard bounces %.1f%%, max %.0f%%; complaints %.2f%%, max %.2f%%).',
                self::HEALTH_DAYS, $bounce * 100, self::HEALTH_MAX_BOUNCE_RATE * 100, $complaint * 100, self::HEALTH_MAX_COMPLAINT_RATE * 100,
            );
        }

        return null;
    }

    protected function mail(FastLaneRequest $request, string $outcome, ?string $reason = null): void
    {
        $user = $request->user ?? User::find($request->user_id);
        if (! $user) {
            return;
        }

        app(PlatformMailer::class)->send(
            $user,
            "fast_lane.{$outcome}",
            new FastLaneDecision($request, $outcome, $reason),
            "fast_lane:{$outcome}:".($request->id ?? 'd'.$request->domain_id).':'.now()->timestamp,
        );
    }
}
