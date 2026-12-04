<?php

namespace App\Support;

use App\Models\McpConnection;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Signs a PERSON out everywhere a session can live, except the one dashboard
 * token they are using right now. Used by password reset/change, "sign out
 * other sessions" and enabling 2FA - the moments the owner is taking an
 * account back from someone else.
 *
 * Deleting Sanctum tokens alone left two doors open: the MCP OAuth tokens
 * (Passport access tokens live 15 days, refresh tokens 30 and can be renewed
 * indefinitely) and the API host's web session from /oauth/handoff, which can
 * approve new MCP clients. Customer API keys and SMTP credentials belong to
 * the ACCOUNT, not the person, and are deliberately left alone - revoking
 * them would stop a business's sending because one person changed a password.
 */
final class CredentialRevoker
{
    /**
     * Returns the number of dashboard tokens revoked and the names of the AI
     * assistant connections cut off, so the caller can tell the person which
     * apps need reconnecting.
     *
     * @return array{sessions: int, mcp_apps: list<string>}
     */
    public static function revokeOtherSessions(User $user, ?int $keepTokenId = null): array
    {
        $count = $user->tokens()
            ->when($keepTokenId, fn ($q) => $q->whereKeyNot($keepTokenId))
            ->delete();

        $apps = McpConnection::where('user_id', $user->id)->pluck('client_name')
            ->map(fn ($name) => $name ?: 'AI assistant')
            ->unique()->values()->all();

        DB::transaction(function () use ($user) {
            if (Schema::hasTable('oauth_access_tokens')) {
                $tokenIds = DB::table('oauth_access_tokens')->where('user_id', $user->id)->pluck('id');

                if ($tokenIds->isNotEmpty()) {
                    DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);
                    DB::table('oauth_access_tokens')->whereIn('id', $tokenIds)->update(['revoked' => true]);
                }
            }

            // The connections are only a listing of those tokens; leaving the
            // rows would show "connected" for clients that can no longer call.
            McpConnection::where('user_id', $user->id)->delete();

            if (config('session.driver') === 'database' && Schema::hasTable(config('session.table', 'sessions'))) {
                DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            }
        });

        return ['sessions' => $count, 'mcp_apps' => $apps];
    }
}
