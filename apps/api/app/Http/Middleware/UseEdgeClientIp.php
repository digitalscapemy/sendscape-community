<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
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
 *
 * With `edge_secret` configured, being an internal peer is not enough: the
 * request must also carry the secret the edge adds (Cloudflare Transform
 * Rule), so a client reaching the origin directly - through Traefik, which is
 * an internal peer too - cannot name its own IP. That check runs whatever
 * REMOTE_ADDR looks like, because the image's nginx already copies
 * CF-Connecting-IP into REMOTE_ADDR from any private peer; such a request
 * resolves to the hop Traefik appended to X-Forwarded-For. The secret header
 * is always stripped before the app sees the request.
 */
class UseEdgeClientIp
{
    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) config('security.client_ip.header');
        $peer = (string) $request->server->get('REMOTE_ADDR');

        $secret = (string) config('security.client_ip.edge_secret');
        $secretHeader = (string) config('security.client_ip.edge_secret_header');
        $presented = $secretHeader === '' ? '' : (string) $request->headers->get($secretHeader);
        if ($secretHeader !== '') {
            $request->headers->remove($secretHeader);
        }

        if ($peer === '') {
            return $next($request);
        }

        $internal = (array) config('security.client_ip.internal_proxies');

        if ($secret !== '' && ! hash_equals($secret, $presented)) {
            // Not delivered by our edge, whatever REMOTE_ADDR says: the
            // image's nginx (serversideup, TRUSTED_PROXY=cloudflare) has
            // already replaced REMOTE_ADDR with CF-Connecting-IP from ANY
            // private peer, so a client reaching Traefik directly could name
            // any address - public or private - there. The hop our own proxy
            // appended to X-Forwarded-For is the real client; fall back to
            // the peer only when no proxy recorded an outside hop.
            $edgeValue = $header === '' ? '' : trim((string) $request->headers->get($header));
            $rewritten = $edgeValue !== '' && $edgeValue === $peer;

            $ip = ($rewritten || IpUtils::checkIp($peer, $internal))
                ? ($this->nearestExternalHop($request, $internal) ?? $peer)
                : $peer;

            $request->server->set('REMOTE_ADDR', $ip);
            $request->headers->remove('X-Forwarded-For');

            return $next($request);
        }

        if (IpUtils::checkIp($peer, $internal)) {
            if ($secret === '') {
                $this->warnUnconfiguredOnce();
            }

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

    /**
     * Right-most X-Forwarded-For entry outside the internal proxies: the
     * address our outermost proxy (Traefik) saw and appended. Entries to its
     * left were supplied by the client and are never used.
     */
    protected function nearestExternalHop(Request $request, array $internal): ?string
    {
        $hops = array_reverse(array_map('trim', explode(',', (string) $request->headers->get('X-Forwarded-For'))));

        foreach ($hops as $hop) {
            if ($hop === '' || ! filter_var($hop, FILTER_VALIDATE_IP)) {
                return null;
            }
            if (! IpUtils::checkIp($hop, $internal)) {
                return $hop;
            }
        }

        return null;
    }

    /**
     * Unset secret = any internal peer is believed, which is only as safe as
     * the origin firewall. Warn at most once a day.
     */
    protected function warnUnconfiguredOnce(): void
    {
        static $warned = false;
        if ($warned) {
            return;
        }
        $warned = true;

        // A file marker, not the cache: under PHP-FPM statics reset per
        // request, and CACHE_STORE=database would cost a query each time.
        $marker = storage_path('framework/cache/client-ip-edge-secret-warned');
        if (is_file($marker) && filemtime($marker) > time() - 86400) {
            return;
        }
        @touch($marker);

        Log::warning('client ip: CLIENT_IP_EDGE_SECRET is not set; the edge client-IP header is trusted from any internal peer');
    }
}
