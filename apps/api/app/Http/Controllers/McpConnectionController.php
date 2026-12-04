<?php

namespace App\Http\Controllers;

use App\Models\McpConnection;
use App\Services\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Dashboard side of the MCP server: the AI assistants page.
 *
 * Connections are listed per ACCOUNT. Owners/admins (keys.read) see every
 * assistant acting on the account - an assistant is a standing credential,
 * the keys.* argument from App\Support\Roles. Anyone else sees only the
 * ones they connected themselves, and may always disconnect their own.
 */
class McpConnectionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $connections = McpConnection::query()
            ->with('user:id,name,email')
            ->where('account_user_id', $request->account()->id)
            ->when(! $request->allows('keys.read'), fn ($q) => $q->where('user_id', $request->user()->id))
            ->latest()
            ->get()
            ->map(fn (McpConnection $c) => [
                'id' => $c->id,
                'client_name' => $c->client_name ?: 'AI assistant',
                'connected_by' => ['name' => $c->user?->name, 'email' => $c->user?->email],
                'mine' => $c->user_id === $request->user()->id,
                'last_used_at' => $c->last_used_at,
                'created_at' => $c->created_at,
            ]);

        return response()->json([
            'data' => $connections,
            'endpoint' => self::apiUrl('/mcp'),
        ]);
    }

    public function destroy(Request $request, McpConnection $connection): JsonResponse
    {
        abort_unless($connection->account_user_id === $request->account()->id, 404);
        abort_unless($request->allows('keys.write') || $connection->user_id === $request->user()->id, 403);

        DB::transaction(function () use ($connection) {
            // Only THIS person's tokens for the client: a client id is public,
            // so someone else may hold tokens for the same one.
            $tokenIds = DB::table('oauth_access_tokens')
                ->where('client_id', $connection->oauth_client_id)
                ->where('user_id', $connection->user_id)
                ->pluck('id');

            DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);
            DB::table('oauth_access_tokens')->whereIn('id', $tokenIds)->update(['revoked' => true]);

            $connection->delete();

            // Retire the client itself only once nobody is connected through it.
            if (! McpConnection::where('oauth_client_id', $connection->oauth_client_id)->exists()) {
                DB::table('oauth_clients')->where('id', $connection->oauth_client_id)->update(['revoked' => true]);
            }
        });

        app(SecurityLog::class)->record('mcp.disconnected', $request->account(), [
            'client' => $connection->client_name,
        ], $request->user());

        return response()->json(['data' => true]);
    }

    /**
     * Step 2 of the OAuth sign-in (see McpOAuthController): a one-time URL
     * that signs the API host's web session in as the dashboard user. Short
     * TTL, single use, bound to the nonce the API host put in the starting
     * browser's session; the cache holds only hashes.
     */
    public function handoff(Request $request): JsonResponse
    {
        $data = $request->validate(['nonce' => ['required', 'string', 'size:40', 'alpha_num']]);
        $code = Str::random(48);

        Cache::put(
            McpOAuthController::HANDOFF_PREFIX.hash('sha256', $code),
            ['user_id' => $request->user()->id, 'nonce' => hash('sha256', $data['nonce'])],
            McpOAuthController::HANDOFF_TTL_SECONDS,
        );

        return response()->json(['url' => self::apiUrl('/oauth/handoff/'.$code)]);
    }

    /**
     * An absolute URL on the API host. Not url(): the SPA reaches this
     * controller through the dashboard host's /api proxy, so the request's own
     * host is the dashboard - and the OAuth session, /mcp and the consent
     * screen all live on APP_URL.
     */
    public static function apiUrl(string $path): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }
}
