<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Make $request->ip() the visitor, not the last proxy hop.
 *
 * Behind Cloudflare -> Traefik -> nginx the forwarded chain ends in internal
 * addresses, and TrustProxies stops at the first hop it does not trust - the
 * Traefik container (a private address in production), which then became the "client"
 * for every signup, limiter and lockout. When the request arrived from an
 * internal proxy and carries a valid edge client-IP header, X-Forwarded-For is
 * REPLACED with that single address, so TrustProxies (which trusts the
 * internal peer) resolves ip() to it.
 *
 * Runs before TrustProxies. The edge header is only honoured from an internal
 * peer: it is only as trustworthy as the network that delivered it. From a
 * public peer (already resolved by nginx) the forwarded list is dropped
 * instead. See config('security.client_ip').
 */
class UseEdgeClientIp
{
    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) config('security.client_ip.header');
        $peer = (string) $request->server->get('REMOTE_ADDR');

        if ($peer === '') {
            return $next($request);
        }

        if (IpUtils::checkIp($peer, (array) config('security.client_ip.internal_proxies'))) {
            $ip = $header === '' ? '' : trim((string) $request->headers->get($header));

            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
                $request->headers->set('X-Forwarded-For', $ip);
            }

            return $next($request);
        }

        // A PUBLIC peer means the web server in front of PHP already resolved
        // the visitor (the serversideup image's nginx runs real_ip over the
        // Cloudflare / private ranges, so REMOTE_ADDR is the real client).
        // TrustProxies would otherwise trust that address as a "proxy" and
        // return the LAST X-Forwarded-For hop instead - the Traefik container
        // (a private address) or a Cloudflare edge, which is what production recorded
        // until 2026-11-11. Dropping the list makes ip() the resolved client,
        // and stops a visitor from naming their own IP in that header.
        $request->headers->remove('X-Forwarded-For');

        return $next($request);
    }
}
