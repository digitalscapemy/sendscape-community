<?php

namespace App\Console\Commands;

use App\Contracts\SendGuard;
use App\Exceptions\DomainRefused;
use App\Mail\Transport\Capability;
use App\Mail\Transport\IdentityNotFound;
use App\Mail\Transport\MailTransport;
use App\Models\Domain;
use App\Services\DomainAlerts;
use App\Services\DomainBlocklist;
use App\Services\DomainManager;
use App\Services\InboundDomains;
use App\Services\TrackingDomains;
use App\Support\DomainOwnership;
use Aws\Exception\AwsException;
use Illuminate\Console\Command;

/**
 * Polls SES for pending domains and flips them to verified once DKIM resolves.
 * Scheduled every few minutes; the dashboard can also trigger an on-demand
 * check via DomainController@verify.
 */
class PollDomainVerification extends Command
{
    protected $signature = 'domains:poll';

    protected $description = 'Poll SES for pending domain verification status';

    public function handle(MailTransport $ses, TrackingDomains $tracking, InboundDomains $inbound, DomainBlocklist $blocklist): int
    {
        // A domain can be verified while its MAIL FROM MX is still propagating,
        // so poll those too. This is also the lazy backfill path: rows that
        // predate the MAIL FROM feature sit at the default 'pending' and get
        // registered with SES on the first run. Closure keeps the OR inside
        // the soft-delete scope.
        // Released rows (suspended account, domains:release-suspended) have no
        // SES identity on purpose: polling them would be one wasted call each
        // every five minutes. The dashboard check re-creates the identity and
        // clears the mark, which brings the row back here.
        $pending = Domain::whereNull('ses_released_at')
            ->where(fn ($q) => $q
                ->where('verification_status', '!=', 'verified')
                ->orWhereIn('mail_from_status', ['pending', 'temporary_failure'])
                ->orWhere('tracking_status', 'pending')
            )->with('user')->get();

        $this->info("Checking {$pending->count()} pending domain(s)...");

        foreach ($pending as $domain) {
            // Same rule as DomainManager::verify(): a domain added before it
            // (or its parent) was blocked must not go on to verify - without
            // this the cron flipped it to verified + sending within 5 minutes
            // of the spammer publishing DKIM. Already-verified rows are left
            // alone; a block never touches existing sending on its own.
            if ($domain->verification_status !== 'verified' && $blocklist->isBlocked($domain->domain)) {
                $this->line("  - {$domain->domain}: blocked, not verifying");

                continue;
            }

            // The edition guard may refuse a domain outright (DomainRefused):
            // never verify those. Cloud holds brand-named domains instead of
            // refusing, so they verify and the send path keeps them quiet.
            if ($domain->verification_status !== 'verified' && $domain->user) {
                try {
                    app(SendGuard::class)->assertDomain($domain->user, $domain->domain);
                } catch (DomainRefused) {
                    $this->line("  - {$domain->domain}: refused by the send guard, not verifying");

                    continue;
                }
            }

            // Another account verified this domain first. Its SES status is the
            // owner's, never this row's - and flipping it would only hit the
            // verified unique index (a warning every run). Same rule as
            // DomainManager::verify().
            if ($domain->verification_status !== 'verified'
                && DomainManager::verifiedElsewhere($domain->domain, $domain->id)) {
                continue;
            }

            try {
                // Identities are regional - ask the domain's own region.
                $domainSes = $ses->forRegion($domain->region);

                try {
                    $status = $domainSes->getIdentity($domain->domain);
                } catch (IdentityNotFound) {
                    $this->line("  - {$domain->domain}: no sending identity yet (created on next dashboard check)");

                    continue;
                } catch (AwsException $e) {
                    // The previous owner's removal deleted the identity.
                    // DomainManager::verify() re-creates it with fresh DKIM on
                    // the customer's next check - the cron does not mint
                    // identities nobody is looking at.
                    if ($e->getAwsErrorCode() === 'NotFoundException') {
                        $this->line("  - {$domain->domain}: no SES identity yet (re-created on next dashboard check)");

                        continue;
                    }

                    throw $e;
                }

                // Register the custom MAIL FROM if SES doesn't have it yet
                // (legacy/restored identities). Deliberately no re-put on
                // 'failed' here - the cron must not mask a real failure as
                // eternal pending; the dashboard "Check status" recovers it.
                // A failing put (permissions, AWS hiccup) must not block the
                // verification-status update below.
                // Same rule as DomainManager::verify() for a driver without
                // a custom MAIL FROM: "success" once the identity verifies.
                $hasMailFrom = $domainSes->supports(Capability::MAIL_FROM);
                $mailFrom = $hasMailFrom ? $domain->expectedMailFromDomain() : null;
                $mailFromStatus = $hasMailFrom
                    ? strtolower($status['mail_from_status'] ?? 'pending')
                    : ($status['verified'] ? 'success' : 'pending');

                // Never reconfigure an identity another account has verified.
                if ($hasMailFrom && ($status['mail_from_domain'] ?? null) !== $mailFrom
                    && ! DomainManager::verifiedElsewhere($domain->domain, $domain->id)) {
                    try {
                        $domainSes->setMailFromDomain($domain->domain, $mailFrom);
                        $mailFromStatus = 'pending';
                    } catch (\Throwable $e) {
                        $this->warn("  ! {$domain->domain} mail-from: {$e->getMessage()}");
                    }
                }

                // Captured before the write - the alert fires on the
                // transition, never on the end state (this runs every 5 min).
                $wasVerification = $domain->verification_status;
                $wasDkim = $domain->dkim_status;

                // A contested domain verifies only for the row that proves it
                // owns the DNS - never for whichever row is polled first.
                $verified = $status['verified'] && DomainOwnership::mayVerify($domain);

                $domain->update([
                    'verification_status' => $verified ? 'verified' : 'pending',
                    'dkim_status' => strtolower($status['dkim_status']),
                    'dkim_tokens' => $status['tokens'] ?: $domain->dkim_tokens,
                    'mail_from_domain' => $mailFrom,
                    'mail_from_status' => $mailFromStatus,
                    'verified_at' => $verified ? ($domain->verified_at ?? now()) : null,
                    'sending_enabled' => $verified,
                    'last_checked_at' => now(),
                ]);

                app(DomainAlerts::class)->afterStatusCheck($domain, $wasVerification, $wasDkim);

                if ($domain->user) {
                    $tracking->sync($domain, $domain->user);
                }

                if ($verified) {
                    $this->line("  ✓ {$domain->domain} verified (mail-from: {$mailFromStatus})");
                }
            } catch (\Throwable $e) {
                $this->warn("  ! {$domain->domain}: {$e->getMessage()}");
            }
        }

        // Receiving waits on the customer's MX change (and, for a domain
        // that sends from another region, the inbound identity's DKIM).
        // check() never throws.
        $inboundPending = Domain::where('inbound_enabled', true)
            ->where(fn ($q) => $q->whereNull('inbound_status')->orWhere('inbound_status', '!=', 'verified'))
            ->get();

        foreach ($inboundPending as $domain) {
            if ($inbound->check($domain)->isReceiving()) {
                $this->line("  ✓ {$domain->domain} receiving");
            }
        }

        return self::SUCCESS;
    }
}
