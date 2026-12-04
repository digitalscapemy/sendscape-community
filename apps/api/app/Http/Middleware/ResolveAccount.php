<?php

namespace App\Http\Middleware;

use App\Models\Membership;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the ACTING ACCOUNT for a dashboard request.
 *
 * Sendscape's tenant key is users.id and always will be: SES tenants
 * (user-{id}), quota_counters, the credits wallet and every invoice hang off
 * it. A team is therefore not a new tenant - it is a set of people allowed to
 * act as an existing one. $request->user() stays the HUMAN; $request->account()
 * is the User row that OWNS the data.
 *
 * Selection is the X-Sendscape-Account header, carrying an account ID. No
 * header, or the caller's own id, means their own account. A header naming an
 * account they are not an active member of is a 403.
 *
 * Membership is verified HERE, on every request, which is why a forged header
 * buys nothing and why removing a member takes effect on their next call
 * without touching their token.
 */
class ResolveAccount
{
    public const HEADER = 'X-Sendscape-Account';

    public function handle(Request $request, Closure $next, string $mode = 'strict'): Response
    {
        $user = $request->user();

        // auth:sanctum always runs first on the routes that use this.
        if (! $user) {
            return $next($request);
        }

        $selected = trim((string) $request->header(self::HEADER));

        $account = $user;
        $membership = null;

        if ($selected !== '' && $selected !== (string) $user->id) {
            // A suspended account is as unreachable to its team as a purged one:
            // EnsureNotSuspended only checks the PERSON, so without this a member
            // could keep reading a suspended account's data through the header.
            $target = ctype_digit($selected) ? User::whereKey((int) $selected)
                ->whereNull('purged_at')
                ->whereNull('suspended_at')
                ->first() : null;

            $membership = $target
                ? Membership::query()
                    ->where('account_user_id', $target->id)
                    ->where('member_user_id', $user->id)
                    ->where('status', Membership::STATUS_ACTIVE)
                    ->first()
                : null;

            if (! $membership) {
                // /auth/me is deliberately LENIENT: it is the endpoint the SPA
                // calls to learn which accounts it may use, so it has to answer
                // even when the stored selection was revoked a second ago. It
                // falls through to the personal account and the SPA redirects.
                if ($mode === 'lenient') {
                    return $next($request);
                }

                return response()->json([
                    'error' => 'account_forbidden',
                    'message' => 'You no longer have access to that account.',
                ], 403);
            }

            $account = $target;
        }

        // Own account: the self-membership row carries the owner role. A
        // missing row degrades to an unsaved owner seat - exactly today's
        // behaviour - rather than locking anyone out.
        $membership ??= Membership::ownerFor($user);

        $request->attributes->set('account', $account);
        $request->attributes->set('membership', $membership);

        return $next($request);
    }
}
