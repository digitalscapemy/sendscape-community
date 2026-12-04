<?php

namespace App\Services;

use App\Mail\DomainStatusChanged;
use App\Models\Domain;

/**
 * Verification-outcome email for a domain.
 *
 * Guarded on the TRANSITION, not the end state: the dashboard polls verify()
 * every 15 seconds while a domain is pending, so anything keyed on "is
 * verified" would mail on every poll. PlatformMailer's dedupe key is the
 * second belt - one mail per domain per outcome, ever.
 */
class DomainAlerts
{
    public function __construct(protected PlatformMailer $mailer) {}

    public function afterStatusCheck(Domain $domain, ?string $previousVerification, ?string $previousDkim): void
    {
        $user = $domain->user;

        if (! $user) {
            return;
        }

        if ($domain->verification_status === 'verified' && $previousVerification !== 'verified') {
            $this->mailer->send(
                $user,
                'domain.verified',
                new DomainStatusChanged($domain, true),
                'domain:'.$domain->id,
            );

            return;
        }

        if ($domain->dkim_status === 'failed' && $previousDkim !== 'failed') {
            $this->mailer->send(
                $user,
                'domain.failed',
                new DomainStatusChanged($domain, false),
                'domain:'.$domain->id.':failed',
            );
        }
    }
}
