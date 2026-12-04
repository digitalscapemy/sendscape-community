<?php

namespace App\Services;

use App\Models\Appeal;
use App\Models\BlockedDomain;
use App\Models\Domain;
use App\Models\User;
use App\Support\SuspensionCategories;
use Illuminate\Support\Facades\Log;

/**
 * Giving a suspended account's SES identities back, without taking the
 * domains away from the account (domains:release-suspended).
 *
 * The row stays - settings, history, API keys - and is marked
 * `ses_released_at`. Only SES is cleaned: the tracking config set, the
 * inbound identity and the sending identity (through DomainTeardown, so a
 * domain shared with another account is never torn down under it).
 *
 * If the suspension is lifted, nothing is re-created eagerly: the customer's
 * next "Check status" re-creates the identity (DomainManager::identityStatus)
 * with fresh DKIM keys. Easy DKIM keys cannot be brought back, so the DKIM
 * CNAMEs change once - that is the price of not holding an identity for an
 * account that may never come back.
 */
class SuspendedDomainRelease
{
    public function __construct(
        protected DomainTeardown $teardown,
        protected TrackingDomains $tracking,
        protected InboundDomains $inbound,
        protected DomainBlocklist $blocklist,
    ) {}

    /** The blocklist reason that ties an automatic block to its account. */
    public static function blockReason(User $user): string
    {
        return "Auto: released from suspended account #{$user->id}";
    }

    /**
     * What a suspended account is told about its domains (Health page, the
     * suspension email): when the sweep will take them out of SES, whether an
     * open appeal is holding it back, and how many are already out. Null when
     * the account is not suspended, the sweep is off, or it has no domains.
     *
     * @return array{days:int, release_at:string, on_hold:bool, pending:int, released:int}|null
     */
    public static function status(User $user): ?array
    {
        $days = DomainLifecycle::suspendedReleaseDays();

        if ($days <= 0 || ! $user->isSuspended() || $user->is_superadmin || $user->purged_at) {
            return null;
        }

        $pending = Domain::where('user_id', $user->id)->whereNull('ses_released_at')->count();
        $released = Domain::where('user_id', $user->id)->whereNotNull('ses_released_at')->count();

        if ($pending === 0 && $released === 0) {
            return null;
        }

        return [
            'days' => $days,
            'release_at' => $user->suspended_at->copy()->addDays($days)->toIso8601String(),
            'on_hold' => $user->appeals()->whereIn('status', Appeal::OPEN)->exists(),
            'pending' => $pending,
            'released' => $released,
        ];
    }

    /**
     * Release one domain. Throws when SES refuses the identity delete; the row
     * is then left unmarked and the next run retries (every step before it is
     * idempotent).
     */
    public function release(Domain $domain, User $owner): void
    {
        // Block BEFORE the identity goes: once it is gone the verified slot is
        // free, and the same person could verify the domain on a new account.
        // Only a verified row proved DNS control - a pending one never did -
        // and only an abuse suspension makes the domain owner the problem
        // (a suspension with no recorded category counts as abuse).
        if ($domain->isVerified() && config('domains.suspended_release_block', true)
            && SuspensionCategories::isAbuse($owner->suspended_source)
            && ! $this->blocklist->isBlocked($domain->domain)) {
            $this->blocklist->block($domain->domain, DomainBlocklist::KIND_SENDING, self::blockReason($owner));
        }

        $tenant = $owner->sesTenantName();

        $this->tracking->teardown($domain, $tenant);
        $this->teardown->remove($domain, $tenant);

        if ($domain->inbound_enabled) {
            $this->inbound->disable($domain);
        }

        $domain->forceFill([
            'verification_status' => 'pending',
            'dkim_status' => 'not_started',
            'mail_from_status' => 'pending',
            'sending_enabled' => false,
            'verified_at' => null,
            'last_checked_at' => null,
            'ses_notifications_at' => null,
            'ses_tenant_at' => null,
            'ses_released_at' => now(),
        ])->save();
    }

    /**
     * The suspension was lifted: drop the blocks this sweep added, so the
     * customer can verify their domains again. Never throws - lifting a
     * suspension must not fail over it.
     */
    public function reinstated(User $user): void
    {
        try {
            $names = Domain::withTrashed()
                ->where('user_id', $user->id)
                ->pluck('domain')
                ->map(fn ($d) => DomainBlocklist::normalize($d))
                ->unique()
                ->all();

            if ($names === []) {
                return;
            }

            BlockedDomain::where('kind', DomainBlocklist::KIND_SENDING)
                ->whereIn('domain', $names)
                ->where('reason', self::blockReason($user))
                ->delete();
        } catch (\Throwable $e) {
            report($e);
            Log::warning('Unblocking released domains failed', ['user' => $user->id, 'error' => $e->getMessage()]);
        }
    }
}
