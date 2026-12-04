<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSuperadmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user?->is_superadmin, 403, 'Forbidden.');

        // Behind a flag that SHIPS OFF. Turning it on in the same deploy that
        // ships 2FA would lock the sole operator out of the panel they need in
        // order to enrol. See config/security.php for the deploy order.
        abort_if(
            config('security.require_superadmin_2fa') && ! $user->hasTwoFactor(),
            403,
            'Two-factor authentication is required for the operator panel.'
        );

        return $next($request);
    }
}
