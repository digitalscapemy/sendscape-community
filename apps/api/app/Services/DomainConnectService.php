<?php

namespace App\Services;

use App\Exceptions\UnsafeUrl;
use App\Models\Domain;
use App\Support\OutboundUrl;
use App\Support\SesRegions;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Domain Connect synchronous flow: detect whether a customer's DNS provider
 * (Cloudflare, GoDaddy, ...) can apply our records for them, and build the
 * signed apply URL their dashboard authorizes with one click.
 *
 * The gate is a live per-provider template-support check, so the frontend
 * button lights up on its own once a provider enables our template - no
 * deploy or flag flip involved.
 */
class DomainConnectService
{
    public function __construct(protected DnsLookup $dns) {}

    /**
     * @return array{supported: bool, provider_name?: string, provider_id?: ?string, url_control_panel?: ?string, url?: string}
     */
    public function statusFor(Domain $domain): array
    {
        // The apply URL must be signed, and the template expects exactly the
        // three SES DKIM tokens - without either there is nothing to offer.
        // The registry template hardcodes the "send" MAIL FROM host and has
        // no tracking CNAME, so a custom return-path or tracking subdomain
        // means the customer adds the records by hand.
        if (! config('services.domain_connect.private_key')
            || count((array) $domain->dkim_tokens) < 3
            || $domain->expectedMailFromDomain() !== 'send.'.$domain->domain
            || $domain->tracking_subdomain
            // Each template hardcodes its DKIM host; a region with no template
            // matching its DKIM host would get records that never verify.
            || ($serviceId = $this->serviceIdFor($domain)) === null) {
            return ['supported' => false];
        }

        // Discovery is a DNS lookup + two provider HTTP calls; cache it so
        // dashboard loads stay cheap. 10 minutes keeps the button appearing
        // shortly after a provider enables our template.
        // v2: cache shape gained provider_id/url_control_panel fields.
        // v3: support depends on the template (serviceId), so it is in the key.
        $discovery = Cache::remember(
            "domain-connect:v3:{$serviceId}:{$domain->domain}",
            600,
            fn () => $this->discover($domain->domain, $serviceId)
        );

        if (! $discovery['supported']) {
            return ['supported' => false];
        }

        $url = $this->buildApplyUrl($domain, $discovery['url_sync_ux'], $serviceId);

        if ($url === null) {
            return ['supported' => false];
        }

        return [
            'supported' => true,
            'provider_name' => $discovery['provider_name'],
            'provider_id' => $discovery['provider_id'] ?? null,
            'url_control_panel' => $discovery['url_control_panel'] ?? null,
            'url' => $url,
        ];
    }

    /**
     * Steps 1-3 of the sync flow: _domainconnect TXT -> provider settings ->
     * does this provider support our template? Any failure means "no button",
     * never an error - manual records remain the fallback.
     *
     * Note the added domain is treated as the registrable domain: a subdomain
     * add (mail.example.com) simply fails discovery. No host= support in v1.
     *
     * @return array{supported: bool, provider_name?: string, provider_id?: ?string, url_control_panel?: ?string, url_sync_ux?: string}
     */
    /**
     * Which registry template fits this domain: the base "email" template
     * (DKIM at dkim.amazonses.com, MX region as a variable) or a regional one
     * whose DKIM + MX hosts are fixed. Null = no template can verify it.
     */
    public function serviceIdFor(Domain $domain): ?string
    {
        $region = $domain->region ?: SesRegions::default();

        if (SesRegions::dkimDomain($region) === SesRegions::DEFAULT_DKIM_DOMAIN) {
            return config('services.domain_connect.service_id');
        }

        return config("services.domain_connect.regional_services.{$region}");
    }

    protected function discover(string $domainName, string $serviceId): array
    {
        $txt = $this->dns->txt("_domainconnect.{$domainName}");

        if ($txt === []) {
            return ['supported' => false];
        }

        // TXT value is the provider's API host, optionally with a path and
        // rarely with a scheme - normalize to host[/path].
        $api = rtrim(preg_replace('#^https?://#i', '', trim($txt[0])), '/. ');

        if ($api === '') {
            return ['supported' => false];
        }

        try {
            // The TXT value is whatever the domain's owner published, so it is
            // an attacker-chosen URL: vet it like a webhook (public IPs only),
            // pin the connection to the vetted addresses and never follow a
            // redirect, or discovery is an SSRF into our own network.
            $addresses = OutboundUrl::assertSafe("https://{$api}", 'Domain Connect endpoints');

            $settings = $this->providerRequest($api, $addresses)->get("https://{$api}/v2/{$domainName}/settings");

            if (! $settings->ok() || ! $this->isHttpsUrl($settings->json('urlSyncUX'))) {
                return ['supported' => false];
            }

            if (! config('services.domain_connect.skip_support_check')
                && ! $this->providerSupportsTemplate($api, $addresses, $serviceId)) {
                return ['supported' => false];
            }
        } catch (UnsafeUrl $e) {
            Log::warning('Domain Connect discovery refused an unsafe endpoint', [
                'domain' => $domainName,
                'endpoint' => $api,
                'error' => $e->getMessage(),
            ]);

            return ['supported' => false];
        } catch (\Throwable $e) {
            Log::warning('Domain Connect discovery failed', [
                'domain' => $domainName,
                'error' => $e->getMessage(),
            ]);

            return ['supported' => false];
        }

        return [
            'supported' => true,
            // Display name for the UI ("Cloudflare"); providerName alone is
            // often a lowercase slug.
            'provider_name' => $settings->json('providerDisplayName')
                ?: ($settings->json('providerName') ?: 'your DNS provider'),
            // Stable identifier (a domain, e.g. "cloudflare.com") - what the
            // frontend keys provider logos off.
            'provider_id' => strtolower($settings->json('providerId') ?? '') ?: null,
            // Optional per-spec: the provider's DNS control panel URL.
            'url_control_panel' => $this->isHttpsUrl($settings->json('urlControlPanel')) ? $settings->json('urlControlPanel') : null,
            'url_sync_ux' => rtrim($settings->json('urlSyncUX'), '/'),
        ];
    }

    /** @param  list<string>  $addresses */
    protected function providerRequest(string $api, array $addresses): PendingRequest
    {
        return Http::timeout(5)
            ->withoutRedirecting()
            ->withOptions(OutboundUrl::pinned("https://{$api}", $addresses));
    }

    /** Provider-supplied links are shown to (and followed by) the customer. */
    protected function isHttpsUrl(mixed $url): bool
    {
        return is_string($url)
            && str_starts_with(strtolower($url), 'https://')
            && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    /** @param  list<string>  $addresses */
    protected function providerSupportsTemplate(string $api, array $addresses, string $serviceId): bool
    {
        $providerId = config('services.domain_connect.provider_id');

        return $this->providerRequest($api, $addresses)
            ->get("https://{$api}/v2/domainTemplates/providers/{$providerId}/services/{$serviceId}")
            ->ok();
    }

    /**
     * The signed apply URL. Per spec the RSA-SHA256 signature covers the full
     * URL-encoded query string excluding the sig/key params, which are
     * appended after signing; key= names the TXT host label under our
     * template's syncPubKeyDomain where the public key is published.
     */
    public function buildApplyUrl(Domain $domain, string $urlSyncUX, ?string $serviceId = null): ?string
    {
        $serviceId ??= $this->serviceIdFor($domain) ?? config('services.domain_connect.service_id');
        $regional = $serviceId !== config('services.domain_connect.service_id');

        $tokens = array_values((array) $domain->dkim_tokens);

        $redirect = rtrim(config('app.frontend_url'), '/')."/user/domains/{$domain->id}?dc=done";

        // The registry template hardcodes the mail-from host label ("send" -
        // per registry quality rules a bare-variable host is a misuse risk),
        // so only the DKIM tokens and SES region travel as variables. If
        // SES_MAIL_FROM_SUBDOMAIN ever changes, the template must too. The
        // region is the domain's own (its MAIL FROM MX is regional). A
        // regional template fixes the MX host itself, so it takes no region.
        $params = [
            'domain' => $domain->domain,
            'dkim1' => $tokens[0],
            'dkim2' => $tokens[1],
            'dkim3' => $tokens[2],
        ];
        if (! $regional) {
            $params['region'] = $domain->region ?: SesRegions::default();
        }
        $params['redirect_uri'] = $redirect;
        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        $key = openssl_pkey_get_private(base64_decode(
            config('services.domain_connect.private_key'), true
        ) ?: '');

        if ($key === false || ! openssl_sign($query, $signature, $key, OPENSSL_ALGO_SHA256)) {
            Log::warning('Domain Connect signing failed - check DOMAIN_CONNECT_PRIVATE_KEY');

            return null;
        }

        $query .= '&sig='.rawurlencode(base64_encode($signature))
            .'&key='.rawurlencode(config('services.domain_connect.key_id'));

        $providerId = config('services.domain_connect.provider_id');

        return "{$urlSyncUX}/v2/domainTemplates/providers/{$providerId}/services/{$serviceId}/apply?{$query}";
    }
}
