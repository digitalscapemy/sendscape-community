<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the internal API used by the Node SMTP daemon with a shared secret.
 */
class AuthenticateSmtpDaemon
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('services.internal.smtp_daemon_token');

        if (! $expected || ! hash_equals($expected, (string) $request->header('x-daemon-token'))) {
            return response()->json(['error' => 'unauthorized'], 401);
        }

        return $next($request);
    }
}
