<?php

namespace App\Http\Middleware;

use App\Models\SuperadminToken;
use App\Services\SecurityLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Operator API tokens (`sa_...`, SuperadminToken) for the local admin MCP /
 * CLI. In the `api` group, ahead of Authenticate (priority list), and a
 * no-op for every request that does not carry an sa_ bearer.
 *
 * An sa_ token is accepted ONLY:
 *  - on /api/superadmin/* (anywhere else it is refused here, and Sanctum
 *    would not recognise it either),
 *  - for GET/HEAD (phase 1 is read-only),
 *  - never on the token management routes themselves,
 *  - from an allowed IP, while unexpired and unrevoked, for an owner who is
 *    still a superadmin and not suspended.
 * It then signs the request in as the owner on the sanctum guard, so the
 * existing auth:sanctum + superadmin middleware and controllers run as for
 * the dashboard. Every call is written to the security ledger.
 */
class AuthenticateSuperadminToken
{
    public const PER_MINUTE = 300;

    public function handle(Request $request, Closure $next): Response
    {
        $bearer = (string) $request->bearerToken();
        if (! str_starts_with($bearer, SuperadminToken::PREFIX)) {
            return $next($request);
        }

        // Decided on the MATCHED route's URI pattern, never on the raw path:
        // the router matches the decoded path, so a string check on the raw
        // one could be walked around with %-encoding (api%2Dtokens). Group
        // middleware runs after routing, so the route is always known here.
        $uri = ltrim((string) $request->route()?->uri(), '/');
        $path = ltrim($request->path(), '/');
        if (! str_starts_with($uri, 'api/superadmin/') || str_starts_with($uri, 'api/superadmin/api-tokens')) {
            return $this->refuse('token_not_allowed_here', 'Superadmin API tokens only work on the superadmin read API.', 403);
        }
        if (! in_array($request->method(), ['GET', 'HEAD'], true)) {
            return $this->refuse('read_only_token', 'This superadmin API token is read-only.', 403);
        }

        $token = SuperadminToken::with('user')->where('token_hash', hash('sha256', $bearer))->first();
        $owner = $token?->user;
        if (! $token || ! $token->isUsable() || ! $owner || ! $owner->is_superadmin || $owner->isSuspended()) {
            return $this->refuse('invalid_token', 'Invalid, expired or revoked superadmin token.', 401);
        }
        if (! $token->allowsIp($request->ip())) {
            return $this->refuse('ip_not_allowed', 'This token is not allowed from your IP address.', 403);
        }

        $key = 'sa-token:'.$token->id;
        if (RateLimiter::tooManyAttempts($key, self::PER_MINUTE)) {
            return $this->refuse('rate_limited', 'Too many requests for this token.', 429);
        }
        RateLimiter::hit($key, 60);

        // last_used at most once a minute: a display field, not a hot write.
        if (Cache::add("sa-token-used:{$token->id}", 1, 60)) {
            $token->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip()])->saveQuietly();
        }
        app(SecurityLog::class)->record('admin.api_token_used', null, [
            'token_id' => $token->id,
            'method' => $request->method(),
            'path' => '/'.$path,
        ], actor: $owner);

        Auth::guard('sanctum')->setUser($owner);
        Auth::shouldUse('sanctum');
        $request->setUserResolver(fn () => $owner);
        $request->attributes->set('superadmin_token', $token);

        return $next($request);
    }

    protected function refuse(string $code, string $message, int $status): Response
    {
        return response()->json(['error' => $code, 'message' => $message], $status);
    }
}
