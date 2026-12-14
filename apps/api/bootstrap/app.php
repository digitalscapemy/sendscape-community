<?php

use App\Http\Middleware\AuthenticateApiKey;
use App\Http\Middleware\AuthenticateSmtpDaemon;
use App\Http\Middleware\DenyFraming;
use App\Http\Middleware\EnforceIdempotency;
use App\Http\Middleware\EnsureAbility;
use App\Http\Middleware\EnsureApiKeyScope;
use App\Http\Middleware\EnsureEmailVerified;
use App\Http\Middleware\EnsureNotSuspended;
use App\Http\Middleware\EnsureSuperadmin;
use App\Http\Middleware\ResolveAccount;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\UseEdgeClientIp;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Sentry\Laravel\Integration;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Public customer API at the root (no /api prefix): /v1/emails
        then: function () {
            Route::middleware('api')->group(base_path('routes/public.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // TLS terminates at EasyPanel's proxy, which forwards plain http.
        // Honoring X-Forwarded-Proto keeps generated URLs (Google OAuth
        // redirect URI, signed URLs) https in production. $request->ip() is
        // the key for every IP-based limiter and the SMTP lockout, so pin
        // TRUSTED_PROXIES to the proxy network's CIDR in production; '*' is
        // the local-dev default only.
        $proxies = array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', '*')))));
        $middleware->trustProxies(at: $proxies === ['*'] ? '*' : $proxies);
        // ...and the hop list alone ends at the Traefik container, so take the
        // visitor from Cloudflare's header when an internal proxy delivered it.
        $middleware->prepend(UseEdgeClientIp::class);

        // Pin the Host header. Absolute URLs (signed verification links,
        // OAuth redirects) are built from it, so an unpinned Host would let a
        // spoofed request mint links pointing at an attacker's domain. Laravel
        // skips this check in the local environment and under tests.
        //
        // TRUSTED_HOSTS is a comma list of exact hostnames, matched anchored
        // (Symfony treats each entry as a regex - a bare "sendscape.ai" would
        // also match "sendscapeXai.com"). localhost and 127.0.0.1 are always
        // allowed so a container-level health check hitting /up directly is
        // never 400'd; subdomains of APP_URL's host are added by Laravel.
        $hosts = array_values(array_unique(array_merge(
            ['localhost', '127.0.0.1'],
            // Default: the dashboard's and the API's own hosts.
            array_filter(array_map('trim', explode(',', (string) env('TRUSTED_HOSTS', implode(',', array_filter([
                parse_url((string) env('FRONTEND_URL'), PHP_URL_HOST),
                parse_url((string) env('APP_URL'), PHP_URL_HOST),
            ])))))),
        )));
        $middleware->trustHosts(
            at: array_map(fn (string $host) => '^'.preg_quote($host, '/').'$', $hosts),
            subdomains: true,
        );

        // Defensive response headers on every API response (both routes/api.php
        // and routes/public.php run through the 'api' group).
        $middleware->appendToGroup('api', SecurityHeaders::class);
        // Quota + IETF rate-limit headers on POST /v1/emails(/batch). In the
        // group so it wraps the route's throttle and sees its headers.
        $middleware->appendToGroup('api', \App\Http\Middleware\SendingQuotaHeaders::class);
        // The priority list would otherwise run throttle OUTSIDE it.
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\ThrottleRequests::class,
            prepend: \App\Http\Middleware\SendingQuotaHeaders::class,
        );
        // The OAuth consent screen and other HTML pages must never be framed.
        $middleware->appendToGroup('web', DenyFraming::class);

        // POST /mcp: the priority list hoists Authenticate to the front, so its
        // 401 would never pass back out through laravel/mcp's header
        // middleware and would carry no WWW-Authenticate. That header is how
        // an OAuth client (claude.ai) finds the discovery document, so it must
        // wrap auth. Covered by McpOAuthFlowTest.
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: AddWwwAuthenticateHeader::class,
        );

        // Operator API tokens (sa_...) for the local admin MCP: a no-op without
        // an sa_ bearer; with one it signs the owner in on the sanctum guard,
        // so it must run before Authenticate.
        $middleware->appendToGroup('api', \App\Http\Middleware\AuthenticateSuperadminToken::class);
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: \App\Http\Middleware\AuthenticateSuperadminToken::class,
        );

        $middleware->alias([
            'api.key' => AuthenticateApiKey::class,
            'smtp.daemon' => AuthenticateSmtpDaemon::class,
            'superadmin' => EnsureSuperadmin::class,
            'account' => ResolveAccount::class,
            'ability' => EnsureAbility::class,
            'verified.email' => EnsureEmailVerified::class,
            'not.suspended' => EnsureNotSuspended::class,
            'suspended.self' => \App\Http\Middleware\AllowSuspendedSelf::class,
            'idempotency' => EnforceIdempotency::class,
            'api.scope' => EnsureApiKeyScope::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Report to Sentry when a DSN is configured; a no-op otherwise.
        Integration::handles($exceptions);

        // /mcp is never a browser page: a missing or bad token must be a JSON
        // 401 (+ WWW-Authenticate), not a redirect to /oauth/login, even when
        // a client sends no Accept header.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('mcp') || $request->expectsJson()
        );

        // The public API promises one error envelope, {error, message}. Route
        // and middleware aborts (404, 403, 429, 5xx) would otherwise fall
        // through to Laravel's bare {message}, which a client branching on
        // `error` reads as undefined.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if (! $request->is('v1/*')) {
                return null;
            }

            $status = $e->getStatusCode();

            return response()->json([
                'error' => match ($status) {
                    404 => 'not_found',
                    405 => 'method_not_allowed',
                    413 => 'payload_too_large',
                    429 => 'rate_limited',
                    default => Str::snake(preg_replace('/HttpException$/', '', class_basename($e)) ?: 'error'),
                },
                'message' => $e->getMessage() ?: 'Request failed.',
            ], $status, $e->getHeaders());
        });
    })->create();
