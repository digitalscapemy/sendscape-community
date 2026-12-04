<?php

namespace App\Services;

use App\Mail\Transport\Capability;
use App\Mail\Transport\Transports;
use App\Models\Domain;
use App\Models\User;
use App\Support\SesRegions;
use Illuminate\Support\Facades\Log;

/**
 * A domain's custom click-tracking subdomain (links.example.com), which SES
 * only supports per CONFIGURATION SET. So a domain with one gets its own set
 * (sendscape-d-{id}) in its region: same SNS event destination as the shared
 * set, CustomRedirectDomain = the subdomain, associated with the owner's
 * tenant. Sends switch to it only once the customer's CNAME resolves
 * (tracking_status = verified), so a tracked link never points at a host
 * that does not exist yet. Like the rest of the SES wiring, nothing here may
 * block adding or verifying a domain: a failed step leaves ses_config_set
 * null and the next verify() tries again.
 */
class TrackingDomains
{
    public function __construct(
        protected SesClient $ses,
        protected DnsLookup $dns,
    ) {}

    public static function setName(Domain $domain): string
    {
        return 'sendscape-d-'.$domain->id;
    }

    /** What the customer CNAMEs the tracking subdomain to. */
    public static function target(string $region): string
    {
        return "r.{$region}.awstrack.me";
    }

    public static function host(Domain $domain): ?string
    {
        return $domain->tracking_subdomain ? "{$domain->tracking_subdomain}.{$domain->domain}" : null;
    }

    /**
     * Create/repair the per-domain set and refresh tracking_status from DNS.
     * Called from DomainManager::create() and verify(). The shared set being
     * configured (SES_CONFIGURATION_SET) is the feature's on-switch here too.
     */
    public function sync(Domain $domain, User $owner): void
    {
        $host = self::host($domain);

        // Custom tracking domains ride on SES configuration sets.
        if (! $host || ! Transports::supports(Capability::TRACKING_DOMAINS)) {
            return;
        }

        if (! $domain->ses_config_set && config('services.ses.configuration_set')) {
            $this->provision($domain, $owner, $host);
        }

        $status = in_array(self::target($domain->region), $this->dns->cname($host), true) ? 'verified' : 'pending';

        if ($domain->tracking_status !== $status) {
            $domain->forceFill(['tracking_status' => $status])->save();
        }
    }

    protected function provision(Domain $domain, User $owner, string $host): void
    {
        $ses = $this->ses->forRegion($domain->region);
        $name = self::setName($domain);

        try {
            $ses->ensureConfigurationSet($name);

            if ($topic = SesRegions::topicArn($ses->region())) {
                $ses->ensureEventDestination($name, $topic);
            }

            $ses->putTrackingDomain($name, $host);

            // SES refuses a tenant send whose set is not associated, so the
            // set is only recorded once that has happened (or there is no
            // tenant to associate with - sends then carry no TenantName).
            if ($owner->sesStamps($domain->region)['tenant_at'] && $domain->ses_tenant_at) {
                $ses->associateConfigSetWithTenant($owner->sesTenantName(), $name);
            }

            $domain->forceFill(['ses_config_set' => $name])->save();
        } catch (\Throwable $e) {
            Log::warning('SES tracking domain setup failed', ['domain' => $domain->domain, 'region' => $domain->region, 'error' => $e->getMessage()]);
        }
    }

    /** Domain removal / transfer: drop the per-domain set. Best effort. */
    public function teardown(Domain $domain, string $tenantName): void
    {
        if (! $domain->ses_config_set) {
            return;
        }

        $ses = $this->ses->forRegion($domain->region);

        try {
            $ses->dissociateConfigSetFromTenant($tenantName, $domain->ses_config_set);
            $ses->deleteConfigurationSet($domain->ses_config_set);
        } catch (\Throwable $e) {
            Log::warning('SES tracking domain teardown failed', ['domain' => $domain->domain, 'error' => $e->getMessage()]);
        }

        $domain->forceFill(['ses_config_set' => null, 'tracking_status' => $domain->tracking_subdomain ? 'pending' : null])->save();
    }
}
