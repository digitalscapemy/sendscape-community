<?php

namespace App\Http\Middleware;

use App\Models\QuotaCounter;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Quota + rate-limit headers on the send endpoints (Resend's model,
 * 2026-12-05), so a client can throttle itself without polling /v1/usage:
 *
 *   ratelimit-limit / ratelimit-remaining / ratelimit-reset / retry-after
 *       IETF draft-ietf-httpapi-ratelimit-headers, mirrored from the
 *       throttle middleware's X-RateLimit-* pair
 *   X-Sendscape-Daily-Quota / X-Sendscape-Monthly-Quota
 *       recipients already counted against the daily / monthly quota
 *
 * Appended to the 'api' group so it wraps the route's throttle middleware
 * and sees its headers on the way out.
 */
class SendingQuotaHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('POST') || ! $request->is('v1/emails', 'v1/emails/batch')) {
            return $response;
        }

        $headers = $response->headers;
        if ($headers->has('X-RateLimit-Limit')) {
            $headers->set('ratelimit-limit', $headers->get('X-RateLimit-Limit'));
            $headers->set('ratelimit-remaining', $headers->get('X-RateLimit-Remaining', '0'));
            $headers->set('ratelimit-reset', $headers->has('X-RateLimit-Reset')
                ? (string) max(0, (int) $headers->get('X-RateLimit-Reset') - time())
                : '60');
        }

        $user = $request->user();
        if ($user && $user->getTable() === 'users') {
            $headers->set('X-Sendscape-Daily-Quota', (string) QuotaCounter::currentDayCount($user));
            $headers->set('X-Sendscape-Monthly-Quota', (string) QuotaCounter::currentMonthCount($user));
        }

        return $response;
    }
}
