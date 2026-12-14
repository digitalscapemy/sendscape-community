<?php

namespace App\Http\Middleware;

use App\Models\ApiKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route gate for API key permissions on /v1, applied per route group as
 * `api.scope:full` (the twin of `ability:` on the dashboard). A key resolved
 * by AuthenticateApiKey sits on the request; a sending-only key may only send.
 */
class EnsureApiKeyScope
{
    public function handle(Request $request, Closure $next, string ...$scopes): Response
    {
        $key = $request->attributes->get('api_key');

        if (in_array('full', $scopes, true) && $key instanceof ApiKey && ! $key->hasFullAccess()) {
            return response()->json([
                'error' => 'insufficient_scope',
                'message' => 'This API key has sending access only. Create a key with full access to read email data.',
            ], 403);
        }

        // `unbound`: account-wide management (automations carry their own From
        // address, events start them, the custom limit caps every domain) is
        // out of reach of a key confined to one domain.
        if (in_array('unbound', $scopes, true) && $key instanceof ApiKey && $key->domain_id) {
            return response()->json([
                'error' => 'key_domain_bound',
                'message' => 'This API key is bound to one domain. Use an unbound key for account-wide actions such as automations, events and the custom sending limit.',
            ], 403);
        }

        return $next($request);
    }
}
