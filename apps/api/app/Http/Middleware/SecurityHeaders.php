<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds defensive HTTP headers to API responses. The API only ever returns JSON
 * and is never embedded in a page, so the policy is strict: deny framing, block
 * MIME sniffing, and a locked-down CSP. (HSTS and Referrer-Policy are added at
 * the EasyPanel edge proxy, so they are intentionally not set here.)
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");

        return $response;
    }
}
