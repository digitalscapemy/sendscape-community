<?php

namespace App\Services;

use App\Contracts\AccountHook;
use App\Models\AccountRestriction;
use App\Models\Appeal;
use App\Models\AppealMessage;
use App\Models\AutomationRunStep;
use App\Models\AutomationVersion;
use App\Models\BroadcastRecipient;
use App\Models\ContactUnsubscribe;
use App\Models\DeferredSend;
use App\Models\FastLaneRequest;
use App\Models\InboundEmail;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\NotificationSend;
use App\Models\QuotaCounter;
use App\Models\SecurityEvent;
use App\Models\SendLogEvent;
use App\Models\SendStream;
use App\Models\Upload;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Support\AccountHooks;
use App\Support\CredentialRevoker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Self-service account deletion. Immediate and irreversible - the type-to-confirm
 * dialog is the safety mechanism, there is no grace period to undo it.
 *
 * Two outcomes, decided by whether anything about the account must outlive it:
 *  - Nothing: the row goes, and every cascadeOnDelete FK cleans up behind it.
 *  - Something (in Cloud: invoices, kept for tax retention, or affiliate
 *    payouts - see the AccountHooks): the row survives as a scrubbed
 *    tombstone. AuthController::login refuses tombstones outright.
 *
 * Either way the real email address is freed, so the person can sign up again.
 *
 * KNOWN GAP (accepted 2026-08-02, revisit as volume grows): this is a
 * reputation reset. SuppressionService::evaluateReputation derives bounce and
 * complaint rates purely from the user's send_logs, which we delete here, and
 * we deliberately free the email - so an account auto-paused by the kill switch
 * can delete itself, re-register on the same address and come back with a clean
 * history on a fresh free plan. That undermines the very thing the kill switch
 * protects: the shared SES account everyone sends through.
 *
 * The cheap fix is in place: SettingsController::destroyAccount refuses while
 * is_paused is set (403, "contact support"), and AuthController refuses the
 * sign-in that would reach it. Operators delete from the superadmin panel
 * (Superadmin\UserController::destroy), which can write a permanent
 * banned_emails row (EmailBans) BEFORE calling purge() - the operator's tool
 * for exactly this case. Still open: carrying the final reputation stats
 * forward for an address that is deleted WITHOUT a ban.
 */
class AccountPurger
{
    public function __construct(protected DomainTeardown $teardown) {}

    public function purge(User $user): void
    {
        // Outside the transaction: these are network calls, and a slow or
        // failing SES must not hold a write lock open.
        $this->releaseDomains($user);
        $this->purgeInboundObjects($user);
        $this->purgeUploads($user);

        // Edition-owned data (Cloud: billing, the affiliate program, ...).
        // Network work first, like the steps above.
        $hooks = AccountHooks::all();
        foreach ($hooks as $hook) {
            $hook->beforePurge($user);
        }

        DB::transaction(function () use ($user, $hooks) {
            // Dropping the credentials is what stops sending. AuthenticateApiKey
            // and the SMTP daemon both resolve from these tables on every
            // request, so revocation takes effect immediately - no pause state
            // or kill switch is involved.
            $user->apiKeys()->delete();
            $user->smtpCredentials()->delete();

            // Every PERSON credential too, on both branches: dashboard tokens,
            // the API host's web session (it can approve new MCP clients),
            // Passport MCP access + refresh tokens and the mcp_connections
            // listing. The Passport tables have no FK to users, so the hard
            // delete would not reach them either, and a tombstone would keep
            // an assistant writing into a "deleted" account for weeks.
            CredentialRevoker::revokeOtherSessions($user);
            if (Schema::hasTable('oauth_auth_codes')) {
                // An unexchanged code would mint a fresh token after the purge.
                DB::table('oauth_auth_codes')->where('user_id', $user->id)->delete();
            }

            // Before the domains: send_logs.domain_id is nullOnDelete, so the
            // other order would churn every row to null on the way out. The
            // timeline has no FK to the log (see its migration), so explicitly.
            DeferredSend::where('user_id', $user->id)->delete();
            // Bulk guard streams carry a subject sample.
            SendStream::where('user_id', $user->id)->delete();
            // Fast lane evidence includes a sample email.
            FastLaneRequest::where('user_id', $user->id)->delete();
            SendLogEvent::where('user_id', $user->id)->delete();
            $user->sendLogs()->delete();
            // Received mail: the raw objects went before the transaction
            // (purgeInboundObjects - S3 is not transactional), the rows here.
            $user->inboundEmails()->delete();
            $user->domains()->withTrashed()->forceDelete();

            QuotaCounter::where('user_id', $user->id)->delete();

            // Scoped to this user on purpose. Platform-wide suppressions carry
            // user_id IS NULL, apply to every account, and must survive.
            $user->suppressions()->delete();

            // The FK cascades cover the hard-delete branch, but the TOMBSTONE
            // branch keeps the users row - and these carry the deleted
            // person's IP and user-agent history, which a tombstone must not
            // retain. Deleted explicitly so both paths are clean.
            SecurityEvent::where('user_id', $user->id)->delete();
            NotificationSend::where('user_id', $user->id)->delete();

            // Trust & Safety: the appeal thread is the customer's own words,
            // restrictions carry evidence about them - neither outlives the
            // account. policy_acceptances are deliberately KEPT (hashed email,
            // user_id nulled on the hard-delete branch): they are the record of
            // what was agreed that the Terms say we retain for disputes.
            AppealMessage::whereIn('appeal_id', Appeal::where('user_id', $user->id)->select('id'))->delete();
            Appeal::where('user_id', $user->id)->delete();
            AccountRestriction::where('user_id', $user->id)->delete();

            // The marketing audience is OTHER people's personal data (names,
            // emails, unsubscribe tokens) held on this customer's behalf. It
            // has no reason to outlive the account, and on the tombstone
            // branch the FK cascades never fire. Order respects the FKs.
            //
            // Every user-owned table must appear in this transaction - the
            // cascades only cover the hard-delete branch below.
            // Automations: run steps carry rendered output (subjects,
            // addresses), runs and the event log carry contact payloads.
            // Children first, before the contacts they point at.
            AutomationRunStep::whereIn('run_id', $user->automationRuns()->select('id'))->delete();
            $user->automationRuns()->delete();
            AutomationVersion::whereIn('automation_id', $user->automations()->select('id'))->delete();
            $user->automations()->delete();
            $user->contactEvents()->delete();
            $user->eventDefinitions()->delete();

            BroadcastRecipient::whereIn('broadcast_id', $user->broadcasts()->select('id'))->delete();
            $user->broadcasts()->delete();
            $user->contactSegments()->delete(); // after broadcasts: their segment_id FK nulls on delete
            DB::table('contact_group_members')->whereIn('contact_id', $user->contacts()->select('id'))->delete();
            $user->contactGroups()->delete();
            $user->contacts()->delete();
            ContactUnsubscribe::where('user_id', $user->id)->delete();

            // Webhooks: deliveries carry the customer's own payloads, endpoints
            // carry a signing secret. Children first.
            WebhookDelivery::whereIn('endpoint_id', $user->webhookEndpoints()->select('id'))->delete();
            $user->webhookEndpoints()->delete();

            // Seats, both directions. The FK cascades cover the hard-delete
            // branch, but the TOMBSTONE branch keeps the users row - and
            // without this an ex-member would keep acting as a dead account,
            // because the resolver would happily hand them $request->account().
            Membership::where('member_user_id', $user->id)->delete();
            Membership::where('account_user_id', $user->id)->delete();
            Invitation::where('account_user_id', $user->id)->delete();

            // A purge FREES the real address for re-registration, so a live
            // invitation to it would otherwise be acceptable by whoever
            // registers it next. Must run BEFORE the email is scrubbed.
            Invitation::whereRaw('lower(email) = ?', [mb_strtolower((string) $user->email)])->delete();

            // Edition-owned rows go (or close) before the tombstone decision -
            // e.g. a closed affiliate row stops new attribution and voids
            // commissions nobody will ever be paid.
            foreach ($hooks as $hook) {
                $hook->purging($user);
            }

            if (! $this->hasFinancialHistory($user, $hooks)) {
                $user->delete();

                return;
            }

            $extra = [];
            foreach ($hooks as $hook) {
                $extra += $hook->tombstoneAttributes($user);
            }

            $user->forceFill([
                'name' => 'Deleted user',
                // Frees the real address for re-registration - email is unique.
                'email' => "deleted-{$user->id}@deleted.invalid",
                'password' => null,
                'google_id' => null,
                'github_id' => null,
                'avatar' => null,
                'remember_token' => null,
                // Identifying signals a tombstone has no reason to keep. Tax
                // and audit retention needs the row, its payments and the
                // billing country - not where the person signed in from, their
                // browser fingerprint or their 2FA secret. Coarse aggregates
                // (signup_country/channel/platform) stay for reporting.
                'signup_ip' => null,
                'signup_visitor' => null,
                'signup_attribution' => null,
                'last_login_ip' => null,
                'newsletter_consent_ip' => null,
                'email_verification_code' => null,
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'two_factor_last_timestep' => null,
                'purged_at' => now(),
                'is_paused' => true,
                'paused_reason' => 'Account deleted by the customer.',
                'paused_at' => now(),
                'paused_source' => 'account_deleted',
            ] + $extra)->save();
        });

        Log::info('Account purged', ['user' => $user->id]);
    }

    /**
     * Whether anything about this account must outlive it for tax and audit.
     *
     * Edition hooks answer for their own records (Cloud: invoices, and
     * affiliate payouts this company actually sent).
     *
     * @param  list<AccountHook>  $hooks
     */
    protected function hasFinancialHistory(User $user, array $hooks): bool
    {
        foreach ($hooks as $hook) {
            if ($hook->keepsTombstone($user)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Best effort by design: an SES failure must never strand someone in a
     * half-deleted account. The worst case is an orphaned identity for an
     * operator to reap, which is why each failure is logged with its domain.
     *
     * Trashed rows are included because a domain the customer removed earlier
     * may still have a live SES identity if that teardown failed at the time.
     * Repeating it is harmless - deleteEmailIdentity tolerates NotFoundException.
     */
    /**
     * Stored received mail (R2 or the S3 landing bucket) - other people's mail,
     * so they go with the account. A key another account's row still uses
     * (one message to two accounts' domains) stays. Best effort like
     * releaseDomains.
     */
    /**
     * MCP uploads - attachments and hosted images. Images in mail already
     * sent stop loading; that goes with closing the account. Best effort.
     */
    protected function purgeUploads(User $user): void
    {
        $uploads = app(UploadStorage::class);

        Upload::where('user_id', $user->id)->get()->each(fn (Upload $upload) => $uploads->discard($upload));
    }

    protected function purgeInboundObjects(User $user): void
    {
        $stored = InboundEmail::where('user_id', $user->id)->whereNotNull('storage_key')
            ->get(['storage', 'storage_key'])->unique('storage_key');

        foreach ($stored as $row) {
            app(InboundStorage::class)->forget($row->storage, $row->storage_key, exceptUserId: $user->id);
        }
    }

    protected function releaseDomains(User $user): void
    {
        $tenantName = $user->sesTenantName();

        foreach ($user->domains()->withTrashed()->get() as $domain) {
            try {
                // Receiving first: stops the next message landing here and
                // drops the inbound-region identity when it had its own.
                if ($domain->inbound_enabled) {
                    app(InboundDomains::class)->disable($domain);
                }

                $this->teardown->remove($domain, $tenantName);
            } catch (\Throwable $e) {
                Log::warning('SES teardown failed during account purge', [
                    'user' => $user->id,
                    'domain' => $domain->domain,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
