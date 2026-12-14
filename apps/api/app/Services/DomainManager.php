<?php

namespace App\Services;

use App\Contracts\SendGuard;
use App\Exceptions\DomainRefused;
use App\Mail\Transport\Capability;
use App\Mail\Transport\IdentityNotFound;
use App\Mail\Transport\MailTransport;
use App\Models\ApiKey;
use App\Models\Broadcast;
use App\Models\Domain;
use App\Models\FastLaneRequest;
use App\Models\User;
use App\Support\DomainOwnership;
use App\Support\PublicSuffixList;
use App\Support\SesRegions;
use Aws\Exception\AwsException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The domain lifecycle against the mail transport (SES on Cloud), for one
 * owning account. Shared by the
 * customer DomainController and the superadmin UserDomainController so an
 * operator adding a domain on someone's behalf goes through exactly the same
 * SES wiring, heal paths and tenancy guard as the customer would.
 */
class DomainManager
{
    public function __construct(
        protected MailTransport $ses,
        protected TenantProvisioner $provisioner,
        protected DomainTeardown $teardown,
        protected DomainBlocklist $blocklist,
        protected TrackingDomains $tracking,
        protected InboundDomains $inbound,
    ) {}

    /** The transport for this domain's region - every identity call goes through it. */
    protected function sesFor(Domain|string $region): MailTransport
    {
        return $this->ses->forRegion($region instanceof Domain ? $region->region : $region);
    }

    /** One DNS label: what a return-path or tracking subdomain may be. */
    public const LABEL_PATTERN = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/i';

    /**
     * Validation for the optional add-domain settings, shared by the
     * customer and superadmin controllers. Region is checked against the
     * ENABLED list here; create() re-checks it for every other caller.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function optionRules(): array
    {
        return [
            'region' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', SesRegions::enabled())],
            'return_path' => ['sometimes', 'nullable', 'string', 'max:63', 'regex:'.self::LABEL_PATTERN],
            'tracking_subdomain' => ['sometimes', 'nullable', 'string', 'max:63', 'regex:'.self::LABEL_PATTERN, 'different:return_path'],
            'track_opens' => ['sometimes', 'boolean'],
            'track_clicks' => ['sometimes', 'boolean'],
        ];
    }

    /** The region a new domain lands in when the caller did not pick one. */
    public static function defaultRegionFor(User $owner): string
    {
        return SesRegions::recommendedFor($owner->country ?: $owner->signup_country);
    }

    /**
     * Add (or restore a soft-deleted) domain for $owner.
     *
     * @param  bool  $enforceLimit  false only for an operator override.
     * @param  bool  $allowSubdomain  true only for an operator adding on a customer's behalf.
     * @param  array{region?: ?string, return_path?: ?string, tracking_subdomain?: ?string, track_opens?: bool, track_clicks?: bool}  $options
     */
    public function create(User $owner, string $domainName, bool $enforceLimit = true, array $options = [], bool $allowSubdomain = false, bool $refusePaused = true): Domain
    {
        $domainName = strtolower($domainName);

        // A paused account fixes what paused it before it grows. Adding a
        // fresh domain while paused is the classic way round the kill switch
        // (new domain, same list). Operators can still add on its behalf.
        if ($refusePaused && $owner->is_paused) {
            throw DomainRefused::paused();
        }

        // Operator blocklist, subdomains included. Applies to operators adding
        // on a customer's behalf too - lift the block first if it is wrong.
        if ($this->blocklist->isBlocked($domainName)) {
            throw DomainRefused::blocked();
        }

        // Edition guard. Cloud lets a brand-named domain (meta-support.com) in
        // but holds it for brand verification - it may verify, never send.
        app(SendGuard::class)->assertDomain($owner, $domainName);

        $this->assertRegistrable($owner, $domainName, $allowSubdomain);

        // A soft-deleted row still occupies the unique (user_id, domain) pair, so
        // check including trashed: reject live duplicates, but restore + re-provision
        // a previously deleted domain rather than hit the unique constraint.
        $existing = $owner->domains()->withTrashed()->where('domain', $domainName)->first();

        if ($existing && ! $existing->trashed()) {
            throw DomainRefused::duplicate();
        }

        // Per-plan cap, read live like the send quotas. Gates both the create
        // and the restore path - either one adds a live domain. Existing
        // domains above the cap (e.g. after a downgrade) are never removed.
        $limit = $owner->domain_limit;

        if ($enforceLimit && $owner->domains()->count() >= $limit) {
            throw DomainRefused::limitReached($limit);
        }

        // A domain lives in ONE region for good: its identity, DKIM keys and
        // tenant association are regional. A restored row keeps its old
        // region unless the caller picked one.
        $region = $options['region'] ?? $existing?->region ?? self::defaultRegionFor($owner);

        if (! SesRegions::isEnabled($region) && $region !== $existing?->region) {
            throw DomainRefused::regionUnavailable($region);
        }

        $ses = $this->sesFor($region);

        $identity = $ses->createDomainIdentity($domainName);

        // A driver without a custom MAIL FROM (SMTP: the relay owns the
        // Return-Path) gets none, and none of the SES wiring below.
        $hasMailFrom = $ses->supports(Capability::MAIL_FROM);
        $returnPath = strtolower((string) ($options['return_path'] ?? '')) ?: config('services.ses.mail_from_subdomain');
        $mailFromDomain = $hasMailFrom ? $returnPath.'.'.$domainName : null;

        // ONE DOMAIN, ONE ACCOUNT: the first account to verify a domain owns
        // it. The SES identity is account-wide, so while another account holds
        // the verified row this one is "claimed" - the add is allowed (a
        // harmless pending row; a squatter must not be able to block the real
        // owner from adding it first), but it must not touch the owner's
        // identity at all: no MAIL FROM rewrite (a configurable return_path
        // would break the owner's alignment), no notification topics, no
        // association with this account's tenant, no tracking set. verify()
        // refuses it with domain_claimed until the owner removes theirs.
        $claimed = self::verifiedElsewhere($domainName);

        // MAIL FROM is branding + SPF alignment, not a sending gate (SES falls
        // back to its own Return-Path until the MX resolves) - never fail
        // domain creation over it.
        if (! $claimed && $hasMailFrom) {
            try {
                $ses->setMailFromDomain($domainName, $mailFromDomain);
            } catch (\Throwable $e) {
                Log::warning('SES set MAIL FROM failed', ['domain' => $domainName, 'error' => $e->getMessage()]);
            }
        }

        // Bounce/Complaint/Delivery notifications must reach our SNS webhook or
        // this domain sends blind (no auto-suppression). Still never blocks
        // domain creation - verify() and domains:sync-notifications heal a
        // failed put via the null timestamp.
        $notificationsAt = $claimed || ! $ses->supports(Capability::NOTIFICATION_TOPICS) ? null : $this->trySetNotificationTopics($domainName, $region);

        // Per-customer reputation isolation: tenant + identity association.
        // Same non-blocking contract; healed by verify() / ses:sync-tenants.
        $tenantAt = $claimed || ! $ses->supports(Capability::TENANTS) ? null : $this->trySetupTenant($owner, $domainName, $region);

        $tracking = strtolower((string) ($options['tracking_subdomain'] ?? '')) ?: null;
        $settings = [
            'region' => $region,
            'tracking_subdomain' => $tracking,
            'tracking_status' => $tracking ? 'pending' : null,
            'ses_config_set' => null,
            'track_opens' => (bool) ($options['track_opens'] ?? false),
            'track_clicks' => (bool) ($options['track_clicks'] ?? false),
        ];

        if ($existing) {
            // Fast lane was reviewed for the domain as it was; a re-added
            // domain starts over (remove() clears it too - rows removed
            // before that fix may still carry the stamp). Cleared before
            // restore() so the row never comes back with the stamp on.
            $existing->forceFill(['fast_lane_at' => null]);
            $existing->restore();
            $existing->update($settings + [
                'dkim_tokens' => $identity['tokens'],
                'mail_from_domain' => $mailFromDomain,
                'verification_status' => 'pending',
                'dkim_status' => strtolower($identity['status']),
                'mail_from_status' => 'pending',
                'ses_notifications_at' => $notificationsAt,
                'ses_tenant_at' => $tenantAt,
                'verified_at' => null,
                'sending_enabled' => false,
                'last_checked_at' => null,
            ]);

            if (! $claimed) {
                $this->tracking->sync($existing, $owner);
            }

            return $existing->fresh();
        }

        $domain = $owner->domains()->create($settings + [
            'domain' => $domainName,
            'dkim_tokens' => $identity['tokens'],
            'mail_from_domain' => $mailFromDomain,
            'verification_status' => 'pending',
            'dkim_status' => strtolower($identity['status']),
            'mail_from_status' => 'pending',
            'ses_notifications_at' => $notificationsAt,
            'ses_tenant_at' => $tenantAt,
        ]);

        if (! $claimed) {
            $this->tracking->sync($domain, $owner);
        }

        return $domain->fresh();
    }

    /**
     * A subdomain may be added only once its root is VERIFIED on the same
     * account.
     *
     * Subdomains as their own sending domains are worth keeping (Resend
     * recommends them: own DKIM, isolated reputation, e.g. updates.example.com).
     * But a subdomain added on its own is how abusers rotated: one controller
     * of lovie.me handing x.lovie.me, y.lovie.me ... to separate accounts,
     * each passing the exact-name `domain_claimed` check. Requiring the
     * verified root first closes that: only one account can verify lovie.me,
     * so only that account can add anything under it.
     *
     * "Root" comes from the ICANN section of the Public Suffix List, so
     * syarikat.com.my and example.co.uk are roots, and x.duckdns.org (a free
     * subdomain handed out by a company) is a subdomain of duckdns.org - which
     * nobody can verify. Rows added before this rule are untouched; operators
     * can still add a subdomain on request (a team that only controls the
     * DNS of mail.bigcorp.com).
     */
    private function assertRegistrable(User $owner, string $domainName, bool $allowSubdomain): void
    {
        $root = PublicSuffixList::current()->registrableDomain($domainName);

        if ($root === null) {
            throw DomainRefused::invalidDomain();
        }

        if ($allowSubdomain || $root === $domainName) {
            return;
        }

        $rootRow = $owner->domains()->where('domain', $root)->first();

        if ($rootRow?->verification_status === 'verified') {
            return;
        }

        $this->reportSubdomainAttempt($owner, $domainName, $root);

        throw DomainRefused::subdomain($domainName, $root, rootPending: $rootRow !== null);
    }

    /**
     * Tell the operator someone tried to add a subdomain as a sending domain.
     *
     * One security_events row per attempt (operator-only - not in
     * SecurityEventController::CUSTOMER_VISIBLE) and a Slack warning, deduped
     * per account + root for a day so a retrying form cannot flood the
     * channel. The loud case is the spam pattern this rule exists for: the
     * root already sits on ANOTHER account, so the warning names those
     * accounts. Never throws - reporting must not change what the customer sees.
     */
    private function reportSubdomainAttempt(User $owner, string $domainName, string $root): void
    {
        try {
            $holders = Domain::query()
                ->where('user_id', '!=', $owner->id)
                ->where(fn ($q) => $q->where('domain', $root)->orWhere('domain', 'like', '%.'.$root))
                ->with('user:id,email')
                ->get(['id', 'user_id', 'domain', 'verification_status']);

            $meta = [
                'domain' => $domainName,
                'root' => $root,
                'other_accounts' => $holders->pluck('user_id')->unique()->values()->all(),
                'signup_ip' => $owner->signup_ip,
                'ip' => request()?->ip(),
            ];

            app(SecurityLog::class)->record('domain.subdomain_refused', $owner, $meta);

            if (! Cache::add("domain:subdomain-attempt:{$owner->id}:{$root}", true, now()->addDay())) {
                return;
            }

            $others = $holders->map(fn (Domain $d) => "{$d->domain} ({$d->verification_status}) on #{$d->user_id} {$d->user?->email}")
                ->unique()->take(10)->implode('; ');

            Log::warning($holders->isEmpty()
                ? "Subdomain add refused: #{$owner->id} {$owner->email} tried {$domainName} (root {$root})"
                : "Subdomain add refused - root held by another account: #{$owner->id} {$owner->email} tried {$domainName}; {$others}",
                $meta + ['user_id' => $owner->id, 'email' => $owner->email]);
        } catch (\Throwable $e) {
            Log::notice('Subdomain attempt report failed', ['domain' => $domainName, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Poll SES for the latest verification state and persist it.
     */
    public function verify(Domain $domain, User $owner): Domain
    {
        // A domain added before its parent was blocked must not go on to verify.
        if ($this->blocklist->isBlocked($domain->domain)) {
            throw DomainRefused::blocked();
        }

        // Also catches lookalikes added before the guard existed.
        app(SendGuard::class)->assertDomain($owner, $domain->domain);

        // SES identities are account-wide, so once any tenant proves DNS control
        // the identity reports "verified" for everyone. While another account
        // holds the verified slot this row is claimed: refuse BEFORE any SES
        // call, whatever SES currently reports - otherwise a second tenant
        // could ride the real owner's DKIM to send spoofed mail, or (while the
        // owner's DNS is briefly broken) re-put MAIL FROM / tenant wiring on
        // the owner's identity. First legitimate verifier wins.
        if ($this->verifiedByAnotherUser($domain)) {
            throw DomainRefused::claimed();
        }

        $ses = $this->sesFor($domain);

        $status = $this->identityStatus($ses, $domain);

        // Heal the custom MAIL FROM config: legacy rows predate it, restored
        // identities may have lost it, and SES does not retry after FAILED on
        // its own - a re-put re-initiates the MX check. Kept after the tenancy
        // guard so a second tenant can't reconfigure the shared identity.
        // MAIL FROM is branding, so a failing put (permissions, AWS hiccup)
        // must never break the status check itself.
        $hasMailFrom = $ses->supports(Capability::MAIL_FROM);
        $mailFrom = $hasMailFrom ? $domain->expectedMailFromDomain() : null;
        // No custom MAIL FROM on this driver: nothing left to set up once the
        // identity verifies, which is what "success" tells the dashboard.
        $mailFromStatus = $hasMailFrom
            ? strtolower($status['mail_from_status'] ?? 'pending')
            : ($status['verified'] ? 'success' : 'pending');

        if ($hasMailFrom && (($status['mail_from_domain'] ?? null) !== $mailFrom || $mailFromStatus === 'failed')) {
            try {
                $ses->setMailFromDomain($domain->domain, $mailFrom);
                $mailFromStatus = 'pending';
            } catch (\Throwable $e) {
                Log::warning('SES set MAIL FROM failed', ['domain' => $domain->domain, 'error' => $e->getMessage()]);
            }
        }

        // Heal notification topics / tenant wiring if create()'s attempt failed
        // (e.g. an IAM gap). The timestamp guards keep the frontend's 15s
        // auto-poll from re-putting on every check.
        $notificationsAt = $domain->ses_notifications_at
            ?? ($ses->supports(Capability::NOTIFICATION_TOPICS) ? $this->trySetNotificationTopics($domain->domain, $domain->region) : null);
        $tenantAt = $domain->ses_tenant_at
            ?? ($ses->supports(Capability::TENANTS) ? $this->trySetupTenant($owner, $domain->domain, $domain->region) : null);

        // Captured before the write so the alert can fire on the TRANSITION.
        // verify() is polled every 15s by the dashboard while a domain is
        // pending, so an end-state check would mail on every poll.
        $wasVerification = $domain->verification_status;
        $wasDkim = $domain->dkim_status;

        // SES's "verified" is shared by every account holding this name; when
        // another account holds it too, this row must also prove it owns the
        // DNS (its own TXT token) - first to check must not simply win.
        $verified = $status['verified'] && DomainOwnership::mayVerify($domain);

        try {
            $domain->update([
                'verification_status' => $verified ? 'verified' : 'pending',
                'dkim_status' => strtolower($status['dkim_status']),
                'dkim_tokens' => $status['tokens'] ?: $domain->dkim_tokens,
                'mail_from_domain' => $mailFrom,
                'mail_from_status' => $mailFromStatus,
                'ses_notifications_at' => $notificationsAt,
                'ses_tenant_at' => $tenantAt,
                'verified_at' => $verified ? ($domain->verified_at ?? now()) : null,
                'sending_enabled' => $verified,
                'last_checked_at' => now(),
            ]);
        } catch (QueryException $e) {
            // Lost a concurrent race to the verified slot (partial unique index).
            if ($this->verifiedByAnotherUser($domain)) {
                throw DomainRefused::claimed();
            }

            throw $e;
        }

        app(DomainAlerts::class)->afterStatusCheck($domain, $wasVerification, $wasDkim);

        $this->tracking->sync($domain, $owner);

        // Receiving is checked with the domain, so the dashboard's one
        // "Check status" covers both. Never throws.
        $domain = $this->inbound->check($domain->fresh());

        return $domain->fresh();
    }

    public function remove(Domain $domain, User $owner): void
    {
        // Fast lane does not survive removal: re-adding the domain must go
        // through review again. No mail - the customer removed it themselves.
        app(FastLane::class)->revoke($domain, 'The domain was removed.', mail: false);
        FastLaneRequest::where('domain_id', $domain->id)->where('status', 'pending')
            ->update(['status' => 'withdrawn', 'review_note' => 'The domain was removed.', 'updated_at' => now()]);

        $this->tracking->teardown($domain, $owner->sesTenantName());
        $this->teardown->remove($domain, $owner->sesTenantName());

        // A removed domain stops receiving: its next message finds no
        // enabled row and is dropped. The inbound identity goes with it.
        if ($domain->inbound_enabled) {
            $this->inbound->disable($domain);
        }

        $domain->delete();
    }

    /**
     * Move a domain row - verification, DKIM and tracking included - to
     * another account (operator-only). The SES identity is untouched, so a
     * verified domain keeps sending for its new owner without new DNS.
     *
     * Send history, broadcasts and API keys stay with the old owner: a key
     * bound to this domain goes dead the same way it does when the domain is
     * removed (it can no longer resolve the domain for its own account).
     *
     * @param  bool  $enforceLimit  false only for an operator override.
     */
    public function transfer(Domain $domain, User $from, User $to, bool $enforceLimit = true): Domain
    {
        if ($from->is($to)) {
            throw DomainRefused::sameOwner();
        }

        // A chunk job sends via broadcast->domain directly, so an in-flight
        // broadcast would keep mailing from a domain the sender no longer owns.
        $inFlight = Broadcast::where('user_id', $from->id)
            ->where('domain_id', $domain->id)
            ->whereIn('status', ['sending', 'scheduled'])
            ->exists();

        if ($inFlight) {
            throw DomainRefused::broadcastInFlight();
        }

        $trashed = $to->domains()->onlyTrashed()->where('domain', $domain->domain)->first();

        if ($to->domains()->where('domain', $domain->domain)->exists()) {
            throw DomainRefused::duplicate();
        }

        if ($enforceLimit && $to->domains()->count() >= $to->domain_limit) {
            throw DomainRefused::limitReached($to->domain_limit);
        }

        // Fast lane was granted to the old owner's use of this domain.
        app(FastLane::class)->revoke($domain, 'The domain moved to another account.', mail: false);

        DB::transaction(function () use ($domain, $to, $trashed) {
            // The target's old soft-deleted row still holds the unique
            // (user_id, domain) pair. Keys bound to it are already dead; drop
            // them first so the FK's nullOnDelete can't widen them to every
            // domain on the account.
            if ($trashed) {
                ApiKey::where('domain_id', $trashed->id)->delete();
                $trashed->forceDelete();
            }

            // Received mail stays with the old owner, like the send history.
            // The endpoint filter names the OLD account's endpoints, so it
            // resets to "all of the new owner's endpoints".
            $domain->forceFill(['user_id' => $to->id, 'ses_tenant_at' => null, 'inbound_endpoint_ids' => null])->save();
        });

        // The per-domain tracking set is associated with the OLD tenant; drop
        // it and let sync() below rebuild it for the new one.
        $this->tracking->teardown($domain, $from->sesTenantName());

        // Reputation follows the domain to the new tenant. Best effort like
        // the rest of the SES wiring: a null ses_tenant_at is healed by
        // verify() and ses:sync-tenants.
        try {
            $this->sesFor($domain)->dissociateIdentityFromTenant($from->sesTenantName(), $domain->domain);
        } catch (\Throwable $e) {
            Log::warning('SES tenant dissociation failed', ['domain' => $domain->domain, 'error' => $e->getMessage()]);
        }

        $domain->forceFill(['ses_tenant_at' => $this->trySetupTenant($to, $domain->domain, $domain->region)])->save();

        $this->tracking->sync($domain->fresh(), $to);

        return $domain->fresh();
    }

    public function present(Domain $domain): array
    {
        return [
            'id' => $domain->id,
            'domain' => $domain->domain,
            'verification_status' => $domain->verification_status,
            'dkim_status' => $domain->dkim_status,
            'mail_from_domain' => $domain->mail_from_domain,
            'mail_from_status' => $domain->mail_from_status,
            'region' => $domain->region,
            'region_label' => SesRegions::label($domain->region),
            'tracking_subdomain' => $domain->tracking_subdomain,
            'tracking_status' => $domain->tracking_status,
            'sending_enabled' => $domain->sending_enabled,
            // Disabled on its own bounce/complaint rate (DomainHealth); null when sending.
            'disabled' => DomainHealth::present($domain),
            'track_opens' => (bool) $domain->track_opens,
            'track_clicks' => (bool) $domain->track_clicks,
            // Per-domain fast lane (App\Services\FastLane); null when off.
            'fast_lane_at' => $domain->fast_lane_at?->toIso8601String(),
            'verified_at' => $domain->verified_at,
            'last_checked_at' => $domain->last_checked_at,
            // Removed automatically on this date unless verified first
            // (config/domains.php); null once verified.
            'auto_delete_at' => $domain->isVerified() ? null : $domain->auto_delete_at,
            // Another account verified this domain first - the UI shows an
            // "in use" state instead of DNS records that can never verify here.
            'claimed' => $domain->verification_status !== 'verified' && $this->verifiedByAnotherUser($domain),
            // Taken out of SES while the account was suspended
            // (domains:release-suspended). The next check re-creates it with
            // NEW DKIM records, so the UI explains why the records changed.
            'released_at' => $domain->ses_released_at,
            'dns_records' => $domain->dnsRecords(),
            // Another account added this domain too: verifying here also needs
            // this row's own TXT token in DNS (DomainOwnership).
            'ownership' => DomainOwnership::required($domain)
                ? ['required' => true, 'record' => DomainOwnership::record($domain)]
                : ['required' => false],
            'inbound' => $this->inbound->present($domain),
            // Cloud: brand verification state (required / pending / authorized
            // / rejected); null when no protected brand is involved.
            'brand' => app(SendGuard::class)->presentDomain($domain),
        ];
    }

    /**
     * The identity's live status - re-creating it when SES no longer has it.
     *
     * The identity disappears under a pending row when the verified owner
     * removes the domain (DomainTeardown deletes it so nobody inherits the
     * owner's DKIM). Re-creating gives this row FRESH DKIM keys, so it has to
     * prove DNS control itself - the old CNAMEs in the previous owner's zone
     * point at keys that no longer exist. The SES wiring is reset so the heal
     * steps below register topics, tenant and MAIL FROM on the new identity.
     */
    protected function identityStatus(MailTransport $ses, Domain $domain): array
    {
        try {
            return $ses->getIdentity($domain->domain);
        } catch (IdentityNotFound) {
            // Fall through: re-create it below.
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'NotFoundException') {
                throw $e;
            }
        }

        $identity = $ses->createDomainIdentity($domain->domain);

        $domain->forceFill([
            'dkim_tokens' => $identity['tokens'],
            'ses_notifications_at' => null,
            'ses_tenant_at' => null,
            // A domain released while its account was suspended is back in
            // SES (with these fresh keys) - the cron may poll it again.
            'ses_released_at' => null,
        ])->save();

        return [
            'verified' => false,
            'dkim_status' => $identity['status'],
            'tokens' => $identity['tokens'],
            'mail_from_domain' => null,
            'mail_from_status' => null,
        ];
    }

    /**
     * Register the SNS notification topics for an identity, returning the
     * timestamp to store on success or null on failure/skip. Feedback wiring
     * must never block the domain flow itself - a null timestamp is healed by
     * verify() and the domains:sync-notifications command.
     */
    protected function trySetNotificationTopics(string $domainName, string $region): ?Carbon
    {
        try {
            return $this->sesFor($region)->setNotificationTopics($domainName) ? now() : null;
        } catch (\Throwable $e) {
            Log::warning('SES set notification topics failed', ['domain' => $domainName, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Ensure the user's SES tenant exists (with the configuration set
     * associated - TenantProvisioner) and associate the identity with it,
     * returning the timestamp to store on success or null on failure/skip.
     * Non-blocking like the other SES wiring: a null stamp is healed by
     * verify() and ses:sync-tenants.
     */
    protected function trySetupTenant(User $user, string $domainName, string $region): ?Carbon
    {
        try {
            if (! $this->provisioner->ensure($user, region: $region)) {
                return null;
            }

            return $this->sesFor($region)->associateIdentityWithTenant($user->sesTenantName(), $domainName) ? now() : null;
        } catch (\Throwable $e) {
            Log::warning('SES tenant setup failed', ['domain' => $domainName, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Whether a different account already holds a verified row for this domain.
     * (The SoftDeletes global scope excludes deleted rows, matching the partial
     * unique index.)
     */
    protected function verifiedByAnotherUser(Domain $domain): bool
    {
        return self::verifiedElsewhere($domain->domain, $domain->id);
    }

    /**
     * Operator: move a domain to another SES region (e.g. its region was
     * paused by AWS). Same row, so API keys bound to it, SMTP credentials,
     * logs and settings stay. A new identity (new Easy DKIM keys) is created
     * in $to and wired like a fresh add; the old one is torn down best effort
     * (a paused region still answers identity calls). The row goes back to
     * pending until the customer publishes the new records - verify() and
     * domains:poll switch sending on again by themselves.
     *
     * Refuses an inbound-enabled domain: receiving is regional too and its
     * MX would need moving separately.
     */
    public function moveRegion(Domain $domain, string $to): Domain
    {
        $from = $domain->region;
        $owner = $domain->user;

        if (! SesRegions::exists($to)) {
            throw DomainRefused::regionUnavailable($to);
        }
        if ($to === $from) {
            throw new DomainRefused('same_region', "{$domain->domain} is already in ".SesRegions::label($to).'.');
        }
        if ($domain->inbound_enabled) {
            throw new DomainRefused('inbound_enabled', 'Turn off receiving for this domain before moving it: its MX is regional too.');
        }
        if (Domain::where('domain', $domain->domain)->where('region', $to)->where('id', '!=', $domain->id)->exists()) {
            throw new DomainRefused('region_taken', "Another account already has {$domain->domain} in ".SesRegions::label($to).'.', 409);
        }

        // 1. The new identity first: if AWS refuses, nothing has changed.
        $ses = $this->sesFor($to);
        $identity = $ses->createDomainIdentity($domain->domain);

        $hasMailFrom = $ses->supports(Capability::MAIL_FROM);
        $suffix = '.'.$domain->domain;
        $returnPath = $domain->mail_from_domain && str_ends_with($domain->mail_from_domain, $suffix)
            ? substr($domain->mail_from_domain, 0, -strlen($suffix))
            : config('services.ses.mail_from_subdomain');
        $mailFromDomain = $hasMailFrom ? $returnPath.$suffix : null;

        if ($hasMailFrom) {
            try {
                $ses->setMailFromDomain($domain->domain, $mailFromDomain);
            } catch (\Throwable $e) {
                Log::warning('SES set MAIL FROM failed', ['domain' => $domain->domain, 'error' => $e->getMessage()]);
            }
        }

        $notificationsAt = $ses->supports(Capability::NOTIFICATION_TOPICS) ? $this->trySetNotificationTopics($domain->domain, $to) : null;
        $tenantAt = $ses->supports(Capability::TENANTS) && $owner ? $this->trySetupTenant($owner, $domain->domain, $to) : null;

        // 2. Tear down the old region's per-domain set and identity. Best
        // effort: a failure leaves an orphan in a region we no longer send
        // from, never a broken domain.
        if ($owner) {
            $this->tracking->teardown($domain, $owner->sesTenantName());
            try {
                $this->teardown->remove($domain, $owner->sesTenantName());
            } catch (\Throwable $e) {
                Log::warning('Old-region identity teardown failed during move', ['domain' => $domain->domain, 'region' => $from, 'error' => $e->getMessage()]);
            }
        }

        // 3. Point the row at the new region, back to pending.
        $domain->forceFill([
            'region' => $to,
            'dkim_tokens' => $identity['tokens'],
            'dkim_status' => strtolower($identity['status']),
            'mail_from_domain' => $mailFromDomain,
            'mail_from_status' => 'pending',
            'verification_status' => 'pending',
            'verified_at' => null,
            'sending_enabled' => false,
            'last_checked_at' => null,
            'ses_notifications_at' => $notificationsAt,
            'ses_tenant_at' => $tenantAt,
            'ses_config_set' => null,
            'tracking_status' => $domain->tracking_subdomain ? 'pending' : null,
        ])->save();

        if ($owner) {
            $this->tracking->sync($domain, $owner);
        }

        return $domain->fresh();
    }

    /**
     * Whether some row other than $exceptId holds the verified slot for this
     * domain - i.e. the shared SES identity belongs to that account and must
     * not be reconfigured from here.
     */
    public static function verifiedElsewhere(string $domainName, ?int $exceptId = null): bool
    {
        return Domain::where('domain', strtolower($domainName))
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->where('verification_status', 'verified')
            ->exists();
    }
}
