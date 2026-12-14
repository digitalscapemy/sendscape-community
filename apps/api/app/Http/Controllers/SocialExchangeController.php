<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SecurityLog;
use App\Support\DashboardToken;
use App\Support\SocialExchange;
use App\Support\TwoFactorChallenge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * POST /auth/social/exchange - the last step of a Google/GitHub sign-in.
 *
 * Provider-agnostic: the code says which provider minted it. See
 * SocialExchange for why the callback no longer hands out a token itself.
 */
class SocialExchangeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:128'],
            'nonce' => ['required', 'string', 'max:128'],
        ]);

        $payload = SocialExchange::consume($data['code'], $data['nonce']);
        $user = $payload ? User::find($payload['user_id']) : null;

        // One message for unknown, expired, reused and foreign alike.
        if (! $payload || ! $user || $user->isPurged()) {
            throw ValidationException::withMessages([
                'code' => 'This sign-in link has expired. Sign in again.',
            ]);
        }

        // 2FA has to hold here too, or this route IS the bypass: an attacker
        // with a compromised provider session would walk straight past it.
        if ($user->hasTwoFactor()) {
            return response()->json([
                'two_factor' => true,
                'challenge' => TwoFactorChallenge::issue($user),
                'expires_in' => TwoFactorChallenge::TTL_SECONDS,
                'new' => (bool) $payload['new'],
            ]);
        }

        // Suspended accounts sign in to limited mode (health + appeals only),
        // same as the password form - see AuthController::login.
        app(SecurityLog::class)->record('auth.login', $user, ['via' => $payload['provider']], $user);
        $user->stampLogin($request->ip());

        return response()->json([
            'token' => DashboardToken::mint($user),
            // Tells the SPA this sign-in CREATED the account, so the ad
            // pixels fire their registration event once.
            'new' => (bool) $payload['new'],
        ]);
    }
}
