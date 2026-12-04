<?php

namespace App\Http\Controllers;

use App\Models\Domain;
use App\Services\DomainManager;
use App\Services\InboundDomains;
use App\Services\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Receiving settings for ONE domain. Each domain on an account is managed
 * here on its own; nothing on this controller reaches another domain.
 */
class DomainInboundController extends Controller
{
    public function __construct(
        protected InboundDomains $inbound,
        protected DomainManager $domains,
    ) {}

    /**
     * PATCH /domains/{domain}/inbound - {enabled?, mode?, addresses?, endpoint_ids?}.
     * Turning it on needs the MX change the dashboard warns about; the
     * request itself only records intent and starts checking.
     */
    public function update(Request $request, Domain $domain): JsonResponse
    {
        $this->authorizeDomain($request, $domain);

        $request->validate(['enabled' => ['sometimes', 'boolean']]);

        if ($request->has('enabled')) {
            $enabled = $request->boolean('enabled');

            if ($enabled && ! $domain->inbound_enabled) {
                $domain = $this->inbound->enable($domain);
                app(SecurityLog::class)->record('domain.inbound_enabled', $request->account(), ['domain' => $domain->domain]);
            } elseif (! $enabled && $domain->inbound_enabled) {
                $domain = $this->inbound->disable($domain);
                app(SecurityLog::class)->record('domain.inbound_disabled', $request->account(), ['domain' => $domain->domain]);
            }
        }

        $settings = $request->only(['mode', 'addresses', 'endpoint_ids']);

        if ($settings !== []) {
            $domain = $this->inbound->updateSettings($domain, $request->account(), $settings);
        }

        return response()->json(['data' => $this->domains->present($domain)]);
    }

    /** POST /domains/{domain}/inbound/check - re-read the MX now. */
    public function check(Request $request, Domain $domain): JsonResponse
    {
        $this->authorizeDomain($request, $domain);

        return response()->json(['data' => $this->domains->present($this->inbound->check($domain))]);
    }

    /** GET /domains/{domain}/inbound/stats */
    public function stats(Request $request, Domain $domain): JsonResponse
    {
        $this->authorizeDomain($request, $domain);

        return response()->json(['data' => $this->inbound->stats($domain)]);
    }

    protected function authorizeDomain(Request $request, Domain $domain): void
    {
        abort_unless($domain->user_id === $request->account()->id, 404);
    }
}
