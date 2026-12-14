<?php

namespace App\Http\Controllers\Internal;

use App\Exceptions\SendRejected;
use App\Http\Controllers\Controller;
use App\Models\SmtpCredential;
use App\Services\SendCore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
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

        $ttl = $this->ticketTtl();

        return response()->json([
            'ok' => true,
            'user_id' => $cred->user_id,
            'is_paused' => $cred->user->is_paused,
            // Proof that THIS session presented the password. The daemon
            // forwards it on every /relay; see config('security.smtp_relay').
            'ticket' => $this->issueTicket($cred, $ttl),
            'ticket_expires_in' => $ttl,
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
            'ticket' => ['nullable', 'string', 'max:1024'],
        ]);

        $ticket = $data['ticket'] ?? null;
        unset($data['ticket']);

        $cred = SmtpCredential::where('username', $data['username'])->where('active', true)->first();
        if (! $cred || $cred->user->isSuspended()) {
            return response()->json(['error' => 'invalid_credential'], 401);
        }

        // The SMTP username is not a secret (dashboard, customer app config),
        // so the daemon token + a username alone must not be able to send as
        // a customer. A ticket, when sent, is always verified; it is required
        // once SMTP_RELAY_REQUIRE_TICKET is on.
        if ($ticket !== null && $ticket !== '') {
            if (! $this->ticketIsValid($ticket, $cred)) {
                return response()->json(['error' => 'invalid_ticket'], 401);
            }
        } elseif (config('security.smtp_relay.require_ticket')) {
            return response()->json(['error' => 'ticket_required'], 401);
        } else {
            $this->warnLegacyRelayOnce();
        }

        try {
            $log = $this->core->send($cred->user, $data, channel: 'smtp');
        } catch (SendRejected $e) {
            return response()->json(['error' => $e->reason, 'message' => $e->getMessage()], $e->status);
        }

        return response()->json(['id' => $log->id, 'message_id' => $log->ses_message_id], 202);
    }

    protected function ticketTtl(): int
    {
        return max(60, (int) config('security.smtp_relay.ticket_ttl', 1800));
    }

    /**
     * Ticket = base64url(json{c: credential id, u: user id, e: expiry})
     * "." base64url(HMAC-SHA256). The MAC also covers the credential's
     * password hash (never sent), so a ticket dies with a password change,
     * and the key is derived from APP_KEY, so the daemon cannot mint one.
     */
    protected function issueTicket(SmtpCredential $cred, int $ttl): string
    {
        $payload = $this->b64(json_encode([
            'c' => $cred->id,
            'u' => $cred->user_id,
            'e' => now()->getTimestamp() + $ttl,
        ]));

        return $payload.'.'.$this->b64($this->ticketMac($payload, $cred));
    }

    protected function ticketIsValid(string $ticket, SmtpCredential $cred): bool
    {
        $parts = explode('.', $ticket);
        if (count($parts) !== 2) {
            return false;
        }

        [$payload, $mac] = $parts;
        if (! hash_equals($this->b64($this->ticketMac($payload, $cred)), $mac)) {
            return false;
        }

        $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);

        return is_array($claims)
            && (int) ($claims['c'] ?? 0) === (int) $cred->id
            && (int) ($claims['u'] ?? 0) === (int) $cred->user_id
            && (int) ($claims['e'] ?? 0) >= now()->getTimestamp();
    }

    protected function ticketMac(string $payload, SmtpCredential $cred): string
    {
        $key = hash_hmac('sha256', 'sendscape:smtp-relay-ticket:v1', (string) config('app.key'), true);

        return hash_hmac('sha256', $payload.'|'.$cred->password_hash, $key, true);
    }

    protected function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * A ticketless relay is the pre-ticket daemon. Logged at most once a day
     * so the switch to SMTP_RELAY_REQUIRE_TICKET is not forgotten
     * without flooding the log on every message.
     */
    protected function warnLegacyRelayOnce(): void
    {
        static $warned = false;
        if ($warned) {
            return;
        }
        $warned = true;

        // A file marker, not the cache: under PHP-FPM statics reset per
        // request, and CACHE_STORE=database would cost a query each time.
        $marker = storage_path('framework/cache/smtp-relay-legacy-warned');
        if (is_file($marker) && filemtime($marker) > time() - 86400) {
            return;
        }
        @touch($marker);

        Log::warning('smtp relay: message accepted without a relay ticket; set SMTP_RELAY_REQUIRE_TICKET=true once the daemon forwards it');
    }
}
