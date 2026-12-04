<?php

namespace App\Http\Controllers;

use App\Services\SecurityLog;
use App\Support\CredentialRevoker;
use App\Support\DashboardToken;
use App\Support\UserAgent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The customer's active dashboard sessions.
 *
 * Be honest about what these are: bearer tokens in localStorage, not server
 * sessions. There is no idle timeout - a token lives until it is revoked, the
 * password changes, 2FA is switched on, or it reaches the absolute lifetime
 * in config/sanctum.php (30 days). The IP is where the session STARTED;
 * last_used_at is current. No geolocation.
 *
 * The genuinely strong part is revocation: Sanctum resolves the token from the
 * database on every request, so a revoked session dies on its next call.
 */
class SessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $currentId = optional($request->user()->currentAccessToken())->id;

        $sessions = $request->user()->tokens()
            // Only dashboard sessions. A future API-scoped personal token must
            // never appear in a "sign out of your devices" list.
            ->where('name', DashboardToken::NAME)
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (PersonalAccessToken $t) => [
                'id' => $t->id,
                'label' => UserAgent::label($t->user_agent),
                'user_agent' => $t->user_agent,
                'ip_address' => $t->ip_address,
                'created_at' => $t->created_at?->toIso8601String(),
                'last_used_at' => $t->last_used_at?->toIso8601String(),
                'current' => $currentId !== null && $t->id === $currentId,
            ]);

        return response()->json(['data' => $sessions]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $token = $request->user()->tokens()
            ->where('name', DashboardToken::NAME)
            ->whereKey($id)
            ->firstOrFail();

        $signingOutSelf = optional($request->user()->currentAccessToken())->id === $token->id;

        $token->delete();

        app(SecurityLog::class)->record('session.revoked', $request->user());

        // Signing yourself out is allowed; the flag lets the client call
        // logout() cleanly instead of 401-ing on its next poll.
        return response()->json(['data' => true, 'signed_out' => $signingOutSelf]);
    }

    public function revokeOthers(Request $request): JsonResponse
    {
        $currentId = optional($request->user()->currentAccessToken())->id;

        // Same query as the password change. Customer API keys and SMTP
        // credentials live in their own tables, so sending is unaffected.
        $revoked = CredentialRevoker::revokeOtherSessions($request->user(), $currentId);
        $count = $revoked['sessions'];

        app(SecurityLog::class)->record('session.revoked_others', $request->user(), [
            'count' => $count,
        ]);

        return response()->json(['data' => ['revoked' => $count, 'disconnected_ai_apps' => $revoked['mcp_apps']]]);
    }
}
