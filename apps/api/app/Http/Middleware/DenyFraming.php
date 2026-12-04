<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Anti-framing for the API host's HTML pages (the `web` group): the MCP OAuth
 * consent screen, the handoff and done pages. Without it an attacker could
 * frame the consent screen under a decoy and have a signed-in person click
 * "Connect" for a client the attacker started (clickjacking). Only the framing
 * and sniffing rules - SecurityHeaders' default-src 'none' would break the
 * page's own styles.
 */
class DenyFraming
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        if (! $response->headers->has('Content-Security-Policy')) {
            $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        }

        return $response;
    }
}
