<?php

namespace App\Http\Controllers\Internal;

use App\Exceptions\SendRejected;
use App\Http\Controllers\Controller;
use App\Models\SmtpCredential;
use App\Services\SendCore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Internal API for the Node SMTP daemon. The daemon does the TCP/TLS work;
 * authentication, quota and sending all run here so the same SendCore rails
 * apply to SMTP and HTTP identically.
 */
class SmtpRelayController extends Controller
{
    public function __construct(protected SendCore $core) {}

    /**
     * How many FAILED password attempts lock a username+client-IP pair out,
     * and for how long. Successful logins are never limited: SMTP clients
     * legitimately open a fresh connection (with AUTH) per message, so a
     * campaign authenticating many times a second is normal - this is how
     * every major SMTP provider behaves.
     */
    protected const MAX_FAILED_ATTEMPTS = 10;

    protected const LOCKOUT_SECONDS = 60;

    /**
     * POST /internal/smtp/auth - verify SMTP username + password.
     */
    public function authenticate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
            'client_ip' => ['nullable', 'string', 'max:64'],
        ]);

        // Brute-force lockout counts failures per username + connecting client
        // IP (forwarded by the daemon - every customer shares the daemon's own
        // IP). Including the IP means an attacker guessing passwords for a
        // username can't lock the real customer out from their own address.
        $throttleKey = 'smtp-auth:'.Str::lower($data['username']).'|'.($data['client_ip'] ?? 'unknown');

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_FAILED_ATTEMPTS)) {
            return response()->json([
                'ok' => false,
                'error' => 'rate_limited',
                'retry_after' => RateLimiter::availableIn($throttleKey),
            ], 429);
        }

        $cred = SmtpCredential::where('username', $data['username'])->where('active', true)->first();

        if (! $cred || ! $cred->checkPassword($data['password'])) {
            RateLimiter::hit($throttleKey, self::LOCKOUT_SECONDS);

            return response()->json(['ok' => false], 401);
        }

        RateLimiter::clear($throttleKey);

        // Suspended = the credentials stop working, like the dashboard login.
        // Not counted as a failed attempt: the password itself was right.
        if ($cred->user->isSuspended()) {
            return response()->json(['ok' => false, 'error' => 'account_suspended'], 401);
        }

        $cred->forceFill(['last_used_at' => now()])->saveQuietly();

        return response()->json([
            'ok' => true,
            'user_id' => $cred->user_id,
            'is_paused' => $cred->user->is_paused,
        ]);
    }

    /**
     * POST /internal/smtp/relay - accept a parsed message and send it.
     */
    public function relay(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string'],
            'from' => ['required', 'email'],
            'from_name' => ['nullable', 'string', 'max:255'],
            'to' => ['required', 'array'],
            'to.*' => ['email'],
            'subject' => ['nullable', 'string'],
            'html' => ['nullable', 'string'],
            'text' => ['nullable', 'string'],
            'raw' => ['nullable', 'string'],
        ]);

        $cred = SmtpCredential::where('username', $data['username'])->where('active', true)->first();
        if (! $cred || $cred->user->isSuspended()) {
            return response()->json(['error' => 'invalid_credential'], 401);
        }

        try {
            $log = $this->core->send($cred->user, $data, channel: 'smtp');
        } catch (SendRejected $e) {
            return response()->json(['error' => $e->reason, 'message' => $e->getMessage()], $e->status);
        }

        return response()->json(['id' => $log->id, 'message_id' => $log->ses_message_id], 202);
    }
}
