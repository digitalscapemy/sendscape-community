<?php

namespace App\Providers;

use App\Http\Controllers\McpClientRegistrationController;
use App\Http\Middleware\McpAuthenticate;
use App\Http\Middleware\ResolveMcpAccount;
use App\Mcp\Servers\SendscapeServer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;
use Laravel\Passport\Passport;

/**
 * Passport + the remote MCP endpoint (POST https://api.sendscape.ai/mcp).
 *
 * Passport is used ONLY here: the SPA stays on Sanctum and /v1 on ss_ keys.
 * A token carries the single `mcp:use` scope; what each tool may do is the
 * connected person's role on the account they picked (ResolveMcpAccount).
 * Same shape as other Laravel MCP servers.
 */
class McpServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Only authorization-code (+ PKCE) and refresh-token are used. Set in
        // register() so it lands before Passport maps its routes.
        Passport::$deviceCodeGrantEnabled = false;

        // POST /oauth/register with stricter redirect URI rules (loopback-only
        // http, no userinfo/fragment). See McpClientRegistrationController.
        $this->app->bind(OAuthRegisterController::class, McpClientRegistrationController::class);
    }

    public function boot(): void
    {
        $this->normalisePassportKeys();

        Passport::tokensCan([
            'mcp:use' => 'Send email and manage your Sendscape account through an AI assistant',
        ]);
        Passport::setDefaultScope(['mcp:use']);
        Passport::tokensExpireIn(now()->addDays(15));
        Passport::refreshTokensExpireIn(now()->addDays(30));
        Passport::authorizationView('oauth.authorize');

        RateLimiter::for('mcp', function (Request $request) {
            return Limit::perMinute(120)
                ->by('mcp:'.($request->user()?->id ?? $request->ip()))
                ->response(fn (Request $r, array $headers) => response()->json([
                    'error' => 'rate_limited',
                    'message' => 'Too many requests - slow down and retry after '.($headers['Retry-After'] ?? 60).'s.',
                ], 429, $headers));
        });

        // Stateless (no session/CSRF) so a remote client can call it with a
        // bearer token.
        Route::middleware(['throttle:60,1'])->group(function (): void {
            // Discovery (.well-known/*) + Dynamic Client Registration
            // (POST /oauth/register). Public: a client calls these before it
            // has a token. Redirect URIs are checked against config/mcp.php.
            Mcp::oauthRoutes('oauth');
        });

        Mcp::web('/mcp', SendscapeServer::class)
            ->middleware([McpAuthenticate::class, ResolveMcpAccount::class, 'throttle:mcp']);
    }

    /**
     * Turn escaped "\n" in PASSPORT_PRIVATE_KEY / PASSPORT_PUBLIC_KEY into real
     * newlines. EasyPanel injects env vars with no escape processing, so a PEM
     * arrives with literal backslash-n and league reports only "Invalid key
     * supplied" (the Remap MCP outage of 2026-10-19). No-op on correct keys.
     */
    private function normalisePassportKeys(): void
    {
        foreach (['passport.private_key', 'passport.public_key'] as $key) {
            $value = config($key);

            if (is_string($value) && $value !== '' && str_contains($value, '\n')) {
                config([$key => str_replace('\n', "\n", $value)]);
            }
        }
    }
}
