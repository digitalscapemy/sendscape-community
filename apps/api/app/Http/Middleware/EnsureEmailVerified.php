<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Nothing in the dashboard works until the address is proven with the emailed
 * code. Applied to every authenticated dashboard group in routes/api.php; the
 * only routes outside it are the ones the verification screen itself needs
 * (/auth/me, logout, resend, confirm).
 *
 * This used to gate only the sending-capable actions so signup stayed
 * frictionless; spam signups made the whole dashboard the boundary instead.
 *
 * Superadmins pass regardless - the operator's own account was once stuck
 * behind this gate, and they can verify anyone from the panel anyway.
 */
class EnsureEmailVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->isHeld() && ! $user->is_superadmin) {
            return response()->json([
                'error' => 'account_under_review',
                'message' => 'Your account is being reviewed. We will email you once it is approved.',
            ], 403);
        }

        if ($user && $user->email_verified_at === null && ! $user->is_superadmin) {
            return response()->json([
                'error' => 'email_unverified',
                'message' => 'Verify your email address first - enter the code we emailed you.',
            ], 403);
        }

        return $next($request);
    }
}
