<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the internal API used by the Node SMTP daemon with a shared secret,
 * and - when config('security.smtp_relay.daemon_allowed_ips') is set - with
 * an allow-list of the TCP peer (the daemon's address on the internal
 * network). The token compare is constant-time.
 */
class AuthenticateSmtpDaemon
{
    public function handle(Request $request, Closure $next): Response
    {
        $allowed = (array) config('security.smtp_relay.daemon_allowed_ips', []);

        if ($allowed !== []) {
            // The image's nginx (real_ip_header CF-Connecting-IP) rewrites
            // REMOTE_ADDR from that header before PHP runs, so a forged
            // CF-Connecting-IP could otherwise pose as the daemon. The daemon
            // talks to the backend over the internal network and never
            // through Cloudflare, so any request carrying Cloudflare's edge
            // headers is not the daemon. Allow-list the daemon's own address,
            // not a subnet that also holds the reverse proxy.
            if ($request->headers->has('CF-Connecting-IP') || $request->headers->has('CF-Ray')) {
                return response()->json(['error' => 'unauthorized'], 401);
            }

            $peer = (string) $request->server->get('REMOTE_ADDR');

            if ($peer === '' || ! IpUtils::checkIp($peer, $allowed)) {
                return response()->json(['error' => 'unauthorized'], 401);
            }
        }

        $expected = (string) config('services.internal.smtp_daemon_token');

        if ($expected === '' || ! hash_equals($expected, (string) $request->header('x-daemon-token'))) {
            return response()->json(['error' => 'unauthorized'], 401);
        }

        return $next($request);
    }
}
