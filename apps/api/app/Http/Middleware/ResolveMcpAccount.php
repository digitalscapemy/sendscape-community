<?php

namespace App\Http\Middleware;

use App\Mcp\McpContext;
use App\Models\McpConnection;
use App\Models\Membership;
use App\Models\User;
use App\Support\Brand;
use Closure;
use Illuminate\Http\Request;
use Laravel\Passport\AccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * The /mcp twin of ResolveAccount. Runs AFTER McpAuthenticate.
 *
 * An MCP client knows one URL and a bearer token - it cannot send the
 * X-Sendscape-Account header. So the account comes from the credential:
 *   - ss_ key: its owner, as on /v1;
 *   - OAuth token: the mcp_connections row for the token's client, written
 *     when the person picked an account on the consent screen.
 *
 * Membership is re-checked on EVERY request, exactly like the dashboard, so
 * removing a teammate cuts their assistant off on its next call without
 * touching any token. The request attributes the dashboard controllers read
 * (account, membership) are set too, so shared code sees the same shape.
 */
class ResolveMcpAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        if (! $user) {
            return $this->deny('unauthenticated', 'Sign in again.', 401);
        }

        // A deleted account's tombstone: AccountPurger revokes its tokens, but
        // nothing may ever act as one, whatever credential slipped through.
        if ($user->isPurged()) {
            return $this->deny('unauthenticated', 'This account has been deleted.', 401);
        }

        if ($user->isSuspended() && ! $user->is_superadmin) {
            return $this->deny('account_suspended', 'This account has been suspended. Contact '.Brand::supportEmail().'.');
        }

        if ($user->isHeld() && ! $user->is_superadmin) {
            return $this->deny('account_under_review', 'This account is being reviewed by Sendscape.');
        }

        if ($user->email_verified_at === null && ! $user->is_superadmin) {
            return $this->deny('email_unverified', 'Verify your email address in the Sendscape dashboard first.');
        }

        $key = $request->attributes->get('api_key');

        if ($key) {
            $membership = Membership::ownerFor($user);
            $context = new McpContext($user, $user, $membership->role, apiKey: $key);
        } else {
            $context = $this->fromConnection($user);

            if (! $context) {
                return $this->deny('account_forbidden', 'This connection no longer has access to that Sendscape account. Reconnect the assistant.');
            }

            $membership = $context->role === 'owner' && $context->account->is($user)
                ? Membership::ownerFor($user)
                : Membership::query()
                    ->where('account_user_id', $context->account->id)
                    ->where('member_user_id', $user->id)
                    ->first();
        }

        $request->attributes->set(McpContext::ATTRIBUTE, $context);
        $request->attributes->set('account', $context->account);
        $request->attributes->set('membership', $membership);

        return $next($request);
    }

    private function fromConnection(User $user): ?McpContext
    {
        $token = $user->currentAccessToken();
        $clientId = $token instanceof AccessToken ? $token->oauth_client_id : null;

        $connection = $clientId
            ? McpConnection::where('oauth_client_id', $clientId)->where('user_id', $user->id)->first()
            : null;

        // No row: a token approved before account picking existed, or a
        // client that skipped the consent screen. Own account is the only
        // safe default - it never reaches anyone else's data.
        if (! $connection) {
            return new McpContext($user, $user, Membership::ownerFor($user)->role);
        }

        if ($connection->last_used_at === null || $connection->last_used_at->lt(now()->subMinute())) {
            $connection->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        if ($connection->account_user_id === $user->id) {
            return new McpContext($user, $user, Membership::ownerFor($user)->role, connection: $connection);
        }

        $account = User::whereKey($connection->account_user_id)
            ->whereNull('purged_at')
            ->whereNull('suspended_at')
            ->first();

        $membership = $account
            ? Membership::query()
                ->where('account_user_id', $account->id)
                ->where('member_user_id', $user->id)
                ->where('status', Membership::STATUS_ACTIVE)
                ->first()
            : null;

        return $membership ? new McpContext($user, $account, $membership->role, connection: $connection) : null;
    }

    private function deny(string $error, string $message, int $status = 403): Response
    {
        return response()->json(['error' => $error, 'message' => $message], $status);
    }
}
