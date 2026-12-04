<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the "limited mode" routes a SUSPENDED account can still reach:
 * account health, its restriction history, its policy acceptances and its
 * appeals. Everything else stays behind EnsureNotSuspended.
 *
 * A suspended person may only act on their OWN account here - never on a
 * team account through the X-Sendscape-Account header. (ResolveAccount
 * already refuses a suspended TARGET account to its members.)
 */
class AllowSuspendedSelf
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->isSuspended() && ! $user->is_superadmin && $request->account()?->id !== $user->id) {
            return response()->json([
                'error' => 'account_suspended',
                'message' => 'This account has been suspended. You can review the reason and appeal from your own account.',
            ], 403);
        }

        return $next($request);
    }
}
