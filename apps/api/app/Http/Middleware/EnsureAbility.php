<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Role gate for account-scoped routes.
 *
 * Applied in routes/api.php as `ability:domains.write`, so the whole
 * permission surface is readable in one file rather than scattered across
 * controllers where a new endpoint can quietly forget it. An intentional twin
 * of EnsureSuperadmin.
 */
class EnsureAbility
{
    public function handle(Request $request, Closure $next, string $ability): Response
    {
        abort_unless($request->allows($ability), 403, 'Your role does not allow that.');

        return $next($request);
    }
}
