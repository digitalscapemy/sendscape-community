<?php

namespace App\Http\Middleware;

use App\Models\ApiKey;
use App\Support\Brand;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates public API requests via a Bearer key (ss_...). Resolves the
 * key to its owning user and binds it to the request. Used for /v1/* routes.
 */
class AuthenticateApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $plaintext = $request->bearerToken();

        if (! $plaintext || ! str_starts_with($plaintext, 'ss_')) {
            return response()->json(['error' => 'missing_api_key', 'message' => 'Provide your API key as a Bearer token.'], 401);
        }

        $key = ApiKey::findByPlaintext($plaintext);

        if (! $key) {
            return response()->json(['error' => 'invalid_api_key', 'message' => 'The provided API key is invalid.'], 401);
        }

        if ($key->hasExpired()) {
            // A DISTINCT code on purpose: 'invalid_api_key' on an expired key
            // sends a customer hunting for a typo for an hour.
            return response()->json([
                'error' => 'expired_api_key',
                'message' => 'This API key expired on '.$key->expires_at->format('Y-m-d').'. Create a new one in the dashboard.',
            ], 401);
        }

        // An operator-suspended account is locked out of the API entirely, not
        // merely paused - reads included, so the 403 says which lock it is.
        if ($key->user?->isSuspended()) {
            return response()->json([
                'error' => 'account_suspended',
                'message' => 'This account has been suspended. Contact '.Brand::supportEmail().'.',
            ], 403);
        }

        $key->forceFill(['last_used_at' => now()])->saveQuietly();

        $request->setUserResolver(fn () => $key->user);
        $request->attributes->set('api_key', $key);

        return $next($request);
    }
}
