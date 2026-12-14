<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Mail\DomainRegionMoved;
use App\Models\Domain;
use App\Models\User;
use App\Services\DomainHealth;
use App\Services\DomainManager;
use App\Services\FastLane;
use App\Services\PlatformMailer;
use App\Services\PolicyAcceptances;
use App\Services\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An operator managing one customer's domains. Every action runs through the
 * same DomainManager as the customer's own dashboard, so SES wiring, heal
 * paths and the "verified by another account" guard are identical. The one
 * operator-only action is transfer(): an explicit, audited move of a domain
 * row from {user} to another account (DomainManager::transfer()).
 *
 * Routes are scopeBindings()'d: a {domain} that is not {user}'s is a 404.
 */
class UserDomainController extends Controller
{
    public function __construct(protected DomainManager $domains) {}

    public function index(User $user): JsonResponse
    {
        $domains = $user->domains()->latest()->get()
            ->map(fn (Domain $d) => $this->domains->present($d));

        return response()->json(['data' => $domains]);
    }

    public function store(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'domain' => ['required', 'string', 'regex:/^([a-z0-9-]+\.)+[a-z]{2,}$/i', 'max:255'],
            // Operator override of the plan's domain cap for this one add.
            'ignore_limit' => ['sometimes', 'boolean'],
        ] + DomainManager::optionRules());

        $domain = $this->domains->create($user, $data['domain'], enforceLimit: ! $request->boolean('ignore_limit'), options: $data, allowSubdomain: true, refusePaused: false);

        // Not the customer's agreement - recorded as the operator acting for
        // them, so the evidence trail never overstates what they accepted.
        app(PolicyAcceptances::class)->record($user, $request->user(), 'operator', $request, $domain->domain);

        app(SecurityLog::class)->record('admin.domain_added', $user, ['domain' => $domain->domain]);

        return response()->json(['data' => $this->domains->present($domain)], 201);
    }

    public function update(Request $request, User $user, Domain $domain): JsonResponse
    {
        $data = $request->validate([
            'track_opens' => ['sometimes', 'boolean'],
            'track_clicks' => ['sometimes', 'boolean'],
        ]);

        $domain->update($data);

        if ($data !== []) {
            app(SecurityLog::class)->record('admin.domain_tracking_changed', $user, ['domain' => $domain->domain] + $data);
        }

        return response()->json(['data' => $this->domains->present($domain->fresh())]);
    }

    /** Fast lane on or off for one domain, without a customer request. */
    public function fastLane(Request $request, User $user, Domain $domain, FastLane $fastLane): JsonResponse
    {
        $on = $request->validate(['fast_lane' => ['required', 'boolean']])['fast_lane'];

        if ($on) {
            $fastLane->grant($domain, $request->user());
        } else {
            $fastLane->revoke($domain, 'Switched off by Sendscape support.', $request->user());
        }

        return response()->json(['data' => $this->domains->present($domain->fresh())]);
    }

    /** Re-enable a domain DomainHealth disabled on its own rates (Mailgun's support path). */
    public function enable(Request $request, User $user, Domain $domain): JsonResponse
    {
        if (! $domain->isDisabled()) {
            return response()->json(['error' => 'not_disabled', 'message' => 'This domain is not disabled.'], 422);
        }

        app(DomainHealth::class)->reenable($domain, $request->user());

        return response()->json(['data' => $this->domains->present($domain->fresh())]);
    }

    public function verify(User $user, Domain $domain): JsonResponse
    {
        $domain = $this->domains->verify($domain, $user);

        return response()->json(['data' => $this->domains->present($domain)]);
    }

    public function transfer(Request $request, User $user, Domain $domain): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'ignore_limit' => ['sometimes', 'boolean'],
        ]);

        $to = User::whereRaw('lower(email) = ?', [mb_strtolower($data['email'])])
            ->whereNull('purged_at')
            ->first();

        if (! $to) {
            return response()->json(['error' => 'not_found', 'message' => 'No account with that email.'], 422);
        }

        $domain = $this->domains->transfer($domain, $user, $to, enforceLimit: ! $request->boolean('ignore_limit'));

        $meta = ['domain' => $domain->domain, 'from_user_id' => $user->id, 'to_user_id' => $to->id];
        app(SecurityLog::class)->record('admin.domain_transferred_out', $user, $meta);
        app(SecurityLog::class)->record('admin.domain_transferred_in', $to, $meta);

        return response()->json(['data' => $this->domains->present($domain) + ['owner_email' => $to->email]]);
    }

    /**
     * Move the domain to another SES region (its region was paused, or the
     * customer is better served elsewhere). The customer is emailed the new
     * DNS records unless the operator says not to.
     */
    public function moveRegion(Request $request, User $user, Domain $domain): JsonResponse
    {
        $data = $request->validate([
            'region' => ['required', 'string', 'max:32'],
            'notify' => ['sometimes', 'boolean'],
        ]);

        $from = $domain->region;
        $domain = $this->domains->moveRegion($domain, $data['region']);

        app(SecurityLog::class)->record('admin.domain_region_moved', $user, ['domain' => $domain->domain, 'from' => $from, 'to' => $domain->region]);

        if ($request->boolean('notify', true)) {
            app(PlatformMailer::class)->send($user, 'domain.region_moved', new DomainRegionMoved($domain, $from), "domain-moved:{$domain->id}:{$domain->region}:".now()->timestamp);
        }

        return response()->json(['data' => $this->domains->present($domain)]);
    }

    public function destroy(User $user, Domain $domain): JsonResponse
    {
        $name = $domain->domain;

        $this->domains->remove($domain, $user);

        app(SecurityLog::class)->record('admin.domain_removed', $user, ['domain' => $name]);

        return response()->json(['data' => true]);
    }
}
