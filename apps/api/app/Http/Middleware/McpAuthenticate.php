<?php

namespace App\Http\Middleware;

use App\Models\ApiKey;
use Closure;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * /mcp accepts two credentials, like Stripe's and Linear's MCP servers:
 *   - an OAuth access token (Passport, guard `api`) - what claude.ai, ChatGPT
 *     and Cursor obtain through discovery + Dynamic Client Registration;
 *   - an existing ss_ API key, for headless agents and config files.
 *
 * Extends Authenticate on purpose: the middleware priority list wraps every
 * AuthenticatesRequests with AddWwwAuthenticateHeader (bootstrap/app.php), and
 * that header is how an OAuth client finds the discovery document.
 */
class McpAuthenticate extends Authenticate
{
    public function handle($request, Closure $next, ...$guards): Response
    {
        $bearer = (string) $request->bearerToken();

        if (! str_starts_with($bearer, 'ss_')) {
            $this->authenticate($request, ['api']);

            return $next($request);
        }

        // Same checks and codes as AuthenticateApiKey on /v1.
        $key = ApiKey::findByPlaintext($bearer);

        if (! $key) {
            return $this->fail('invalid_api_key', 'The provided API key is invalid.', 401);
        }

        if ($key->hasExpired()) {
            return $this->fail('expired_api_key', 'This API key expired on '.$key->expires_at->format('Y-m-d').'. Create a new one in the dashboard.', 401);
        }

        $key->forceFill(['last_used_at' => now()])->saveQuietly();

        Auth::guard('api')->setUser($key->user);
        Auth::shouldUse('api');
        $request->attributes->set('api_key', $key);

        return $next($request);
    }

    /** /mcp never redirects to a login page - a missing token is a 401. */
    protected function redirectTo(Request $request): ?string
    {
        return null;
    }

    private function fail(string $error, string $message, int $status): Response
    {
        return response()->json(['error' => $error, 'message' => $message], $status);
    }
}
