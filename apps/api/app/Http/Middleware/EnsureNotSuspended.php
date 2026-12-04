<?php

namespace App\Http\Middleware;

use App\Support\Brand;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An operator-suspended account reaches nothing in the dashboard.
 *
 * Suspending already revokes every dashboard token, so in practice nobody
 * arrives here with one - this is the belt to that pair of braces, and what
 * makes a token minted in a race with the suspension worthless anyway.
 *
 * Superadmins pass: an operator can never be suspended (the controller
 * refuses it), and the panel must stay reachable regardless.
 */
class EnsureNotSuspended
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->isSuspended() && ! $user->is_superadmin) {
            return response()->json([
                'error' => 'account_suspended',
                'message' => 'This account has been suspended. Contact '.Brand::supportEmail().'.',
            ], 403);
        }

        return $next($request);
    }
}
