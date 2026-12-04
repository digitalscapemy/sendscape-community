<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainRefused;
use App\Models\Domain;
use App\Services\DomainConnectService;
use App\Services\DomainManager;
use App\Services\PolicyAcceptances;
use App\Support\SesRegions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The customer's own domains. The SES lifecycle itself lives in DomainManager
 * (shared with the superadmin panel); this controller is the account scoping
 * and the HTTP shape around it.
 */
class DomainController extends Controller
{
    public function __construct(protected DomainManager $domains) {}

    public function index(Request $request): JsonResponse
    {
        $domains = $request->account()->domains()->latest()->get()
            ->map(fn (Domain $d) => $this->domains->present($d));

        return response()->json(['data' => $domains]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'domain' => ['required', 'string', 'regex:/^([a-z0-9-]+\.)+[a-z]{2,}$/i', 'max:255'],
            // The sending rules, agreed per domain (config/policies.php
            // required.domain_add). Recorded before the domain exists.
            'accept_policy' => ['required', 'accepted'],
        ] + DomainManager::optionRules(), [
            'accept_policy.required' => 'You must agree to the Acceptable Use Policy and Sending Rules to add a domain.',
            'accept_policy.accepted' => 'You must agree to the Acceptable Use Policy and Sending Rules to add a domain.',
            'region.in' => 'That region is not available for new domains yet.',
            'return_path.regex' => 'Use letters, numbers and hyphens only (one label, e.g. send).',
            'tracking_subdomain.regex' => 'Use letters, numbers and hyphens only (one label, e.g. links).',
            'tracking_subdomain.different' => 'The tracking subdomain must differ from the return-path.',
        ]);

        // Paused accounts are refused inside create(); check first so a refused
        // add never leaves an acceptance row claiming a domain was added.
        if ($request->account()->is_paused) {
            throw DomainRefused::paused();
        }

        app(PolicyAcceptances::class)->record($request->account(), $request->user(), 'domain_add', $request, strtolower($data['domain']));

        $domain = $this->domains->create($request->account(), $data['domain'], options: $data);

        return response()->json(['data' => $this->domains->present($domain)], 201);
    }

    /**
     * The regions the add-domain picker offers, and the one closest to this
     * account (its confirmed country, else the signup country).
     */
    public function regions(Request $request): JsonResponse
    {
        return response()->json([
            'data' => SesRegions::present(),
            'recommended' => DomainManager::defaultRegionFor($request->account()),
        ]);
    }

    public function show(Request $request, Domain $domain): JsonResponse
    {
        $this->authorizeDomain($request, $domain);

        return response()->json(['data' => $this->domains->present($domain)]);
    }

    /**
     * Per-domain open/click tracking (OFF by default - a pixel and rewritten
     * links in transactional mail are the customer's call). Deliberately the
     * only editable fields: everything else on a domain is SES state, not a
     * setting. Takes effect on the next send that carries the configuration
     * set (SendCore::sesOptions).
     */
    public function update(Request $request, Domain $domain): JsonResponse
    {
        $this->authorizeDomain($request, $domain);

        $data = $request->validate([
            'track_opens' => ['sometimes', 'boolean'],
            'track_clicks' => ['sometimes', 'boolean'],
        ]);

        $domain->update($data);

        return response()->json(['data' => $this->domains->present($domain->fresh())]);
    }

    /**
     * Poll SES for the latest verification state and persist it.
     */
    public function verify(Request $request, Domain $domain): JsonResponse
    {
        $this->authorizeDomain($request, $domain);

        $domain = $this->domains->verify($domain, $request->account());

        return response()->json(['data' => $this->domains->present($domain)]);
    }

    /**
     * Domain Connect availability for this domain: whether the customer's DNS
     * provider can auto-apply our records, plus the signed one-click URL.
     */
    public function domainConnect(Request $request, Domain $domain, DomainConnectService $domainConnect): JsonResponse
    {
        $this->authorizeDomain($request, $domain);

        return response()->json(['data' => $domainConnect->statusFor($domain)]);
    }

    public function destroy(Request $request, Domain $domain): JsonResponse
    {
        $this->authorizeDomain($request, $domain);

        $this->domains->remove($domain, $request->account());

        return response()->json(['data' => true]);
    }

    protected function authorizeDomain(Request $request, Domain $domain): void
    {
        abort_unless($domain->user_id === $request->account()->id, 404);
    }
}
