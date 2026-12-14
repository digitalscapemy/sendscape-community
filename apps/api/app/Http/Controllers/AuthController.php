<?php

namespace App\Http\Controllers;

use App\Contracts\SignupGuard;
use App\Events\AccountRegistered;
use App\Http\Controllers\Concerns\PresentsAccount;
use App\Http\Controllers\Concerns\PresentsUser;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\User;
use App\Rules\NotBannedEmail;
use App\Rules\NotBlockedDomainEmail;
use App\Rules\NotDisposableEmail;
use App\Rules\NotDuplicateEmail;
use App\Rules\Turnstile;
use App\Services\AnthropicConfig;
use App\Services\EmailBans;
use App\Services\EmailVerification;
use App\Services\GithubAuthConfig;
use App\Services\GoogleAuthConfig;
use App\Services\PolicyAcceptances;
use App\Services\SecurityAlerts;
use App\Services\SecurityLog;
use App\Services\TwoFactor;
use App\Services\TwoFactorCodes;
use App\Support\CredentialRevoker;
use App\Support\DashboardToken;
use App\Support\DashboardUrl;
use App\Support\QuotaTimezone;
use App\Support\Signups;
use App\Support\Timezones;
use App\Support\TwoFactorChallenge;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /** Wrong 2FA codes per account before sign-in is locked for the window below. */
    public const TWO_FACTOR_MAX_FAILURES = 10;

    public const TWO_FACTOR_LOCK_SECONDS = 3600;

    public static function twoFactorLockKey(User $user): string
    {
        return '2fa-user:'.$user->id;
    }

    use PresentsAccount;
    use PresentsUser;

    /**
     * Public auth capabilities, so the login/register pages know which
     * buttons to render before anyone is authenticated.
     */
    public function config(GoogleAuthConfig $google, GithubAuthConfig $github): JsonResponse
    {
        return response()->json([
            'google' => $google->available(),
            'github' => $github->available(),
            // False on a private instance: the register page says so up front.
            'signups' => Signups::open(),
            // Whether the automation editor shows "Build with AI".
            'automation_ai' => app(AnthropicConfig::class)->available(),
            // Public half of the Turnstile pair, served rather than baked into
            // the frontend bundle so rotating it is a backend env change and
            // not a rebuild. Null when the check is off, which is also how the
            // register form knows not to render the widget.
            'turnstile_site_key' => Turnstile::configured()
                ? (string) config('security.turnstile.site_key')
                : null,
        ]);
    }

    public function register(Request $request): JsonResponse
    {
        // Anti-spam FIRST, on its own. One validate() call reports every
        // failing field at once, so with the token in the same rule set a bot
        // that never solved the challenge still learned "The email has already
        // been taken" - a free account-enumeration oracle. Now nothing about the
        // email is evaluated until the challenge has passed (and throttle:register
        // has already run on the route). Validated once only: Turnstile tokens
        // are single-use, so the main rule set below must not re-verify it.
        //
        // Known residual: a caller who DOES solve a challenge still sees the
        // uniqueness error. Answering an existing email with a success-shaped
        // response is not possible here - register returns a live token and the
        // SPA signs straight in - so each probe costs one solved challenge and a
        // throttle:register slot instead.
        //
        // The rules are swapped rather than the field being left `nullable`
        // with the rule attached: `nullable` makes Laravel SKIP every following
        // rule when the field is absent, which is exactly the case a bot sends.
        $request->validate([
            'turnstile_token' => Turnstile::configured()
                ? ['required', 'string', new Turnstile($request->ip())]
                : ['nullable', 'string'],
        ], [
            'turnstile_token.required' => 'Please complete the anti-spam check and try again.',
        ]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['bail', 'required', 'email', 'max:255', 'unique:users,email', new NotDuplicateEmail, new NotDisposableEmail, new NotBlockedDomainEmail, new NotBannedEmail],
            'password' => ['required', 'string', 'min:8'],
            'newsletter' => ['sometimes', 'boolean'],
            // Terms of Service + Acceptable Use Policy, actively ticked.
            // Recorded with version, IP and browser (PolicyAcceptances).
            'accept_terms' => ['required', 'accepted'],
            // Optional and never enforced: a junk or expired code must not be
            // able to fail a registration, so this only bounds the length.
            'referral_code' => ['sometimes', 'nullable', 'string', 'max:32'],
            // Same never-fails rule for a promo link's code: held on the
            // account and applied once the address is verified (PendingPromo).
            'promo' => ['sometimes', 'nullable', 'string', 'max:64'],
            // Where the visitor came from (ads, organic, social...) - see
            // SignupAttribution. Shape-checked there, never able to fail a signup.
            'attribution' => ['sometimes', 'nullable', 'array'],
            // The browser's zone, locked as the daily-quota zone. Checked by
            // hand rather than Rule::in: browsers and PHP's tzdata disagree
            // on a few ids, and an unknown one must not fail a signup - the
            // account just gets the dashboard's quota-timezone popup instead.
            'timezone' => ['sometimes', 'nullable', 'string', 'max:64'],
        ], [
            'accept_terms.required' => 'You must agree to the Terms of Service and Acceptable Use Policy.',
            'accept_terms.accepted' => 'You must agree to the Terms of Service and Acceptable Use Policy.',
        ]);

        if (! Signups::allows($data['email'])) {
            throw ValidationException::withMessages(['email' => Signups::CLOSED_MESSAGE]);
        }

        try {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two signups for one inbox raced past the validation above.
            throw ValidationException::withMessages(['email' => 'The email has already been taken.']);
        }

        // Not fillable - the client must never be able to set its own origin.
        // This is what makes a spam run correlatable after the fact.
        // Country + day-scoped visitor hash feed superadmin > Analytics (where
        // signups came from); neither is the IP itself.
        $zone = QuotaTimezone::normalize($data['timezone'] ?? null);

        $user->forceFill([
            // Locked at signup (nothing sent yet, so no carry-over). Only the
            // QUOTA zone - display preferences stay out of the register
            // payload's reach (PreferencesApiTest pins that).
            'quota_timezone' => $zone,
            'country' => $zone ? Timezones::countryOf($zone) : null,
            'signup_ip' => $request->ip(),
        ])->save();

        // Marketing consent, only ever via this explicit branch. The column is
        // not fillable, so the payload above cannot set it - and PDPA wants
        // consent to be demonstrable, hence the timestamp and the IP.
        if ($request->boolean('newsletter')) {
            $user->forceFill([
                'notify_product_news' => true,
                'newsletter_consent_at' => now(),
                'newsletter_consent_ip' => $request->ip(),
            ])->save();
        }

        // Where the signup came from (Cloud: country, referral, promo, ad
        // attribution). Deliberately after the user exists; listeners are
        // incapable of throwing - a marketing feature must never be able to
        // fail a signup.
        event(new AccountRegistered($user, $request, 'password', [
            'referral_code' => $data['referral_code'] ?? null,
            'promo' => $data['promo'] ?? null,
            'attribution' => $request->input('attribution'),
        ]));

        // The verification code is the ONLY mail an unproven address gets. The
        // welcome follows once the code is entered (EmailVerification::markVerified),
        // so a bot signing up a stranger's address cannot make us send them more.
        // A held account gets none until an operator approves it.
        app(SignupGuard::class)->registered($user);
        app(EmailVerification::class)->issue($user);

        // Actor passed explicitly: nobody is authenticated yet at this point.
        Membership::createOwner($user);

        app(PolicyAcceptances::class)->record($user, $user, 'register', $request);

        app(SecurityLog::class)->record('account.created', $user, [], $user);

        return $this->tokenResponse($user, 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            // Absent = remembered, so older clients keep today's 30-day session.
            'remember' => ['sometimes', 'boolean'],
        ]);

        $remember = $request->boolean('remember', true);

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! $user->password || $user->isPurged()) {
            // Run a throwaway hash comparison so an unknown email (or a
            // password-less Google account) takes the same time as a wrong
            // password - no timing oracle for account enumeration.
            // A purged account is checked explicitly rather than relying on its
            // scrubbed null password to land here by accident.
            Hash::check($data['password'], '$2y$12$z11RK2fkTxjPWUtNVqevueg.f7Q6C9cwWms94uwr6S59sYNVfuNxC');
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        if (! Hash::check($data['password'], $user->password)) {
            app(SecurityLog::class)->recordFailedLogin($user, $data['email']);

            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        // A SUSPENDED account signs in to limited mode (account health and
        // appeals only - every other route stays behind not.suspended), so the
        // customer can read why and appeal. API keys and SMTP stay dead.

        // The password was correct. If the account is 2FA-protected we stop
        // HERE: no Sanctum token is created, so nothing at this point can
        // call the API.
        if ($user->hasTwoFactor()) {
            return response()->json([
                'two_factor' => true,
                'challenge' => TwoFactorChallenge::issue($user, $remember),
                'expires_in' => TwoFactorChallenge::TTL_SECONDS,
            ]);
        }

        return $this->completeLogin($user, $request, [], $remember);
    }

    /**
     * Exchange a challenge plus a code for a real session.
     *
     * Public route: the caller has no token yet, by design.
     */
    public function twoFactorChallenge(Request $request, TwoFactor $twoFactor, TwoFactorCodes $codes): JsonResponse
    {
        $data = $request->validate([
            'challenge' => ['required', 'string'],
            'code' => ['required', 'string', 'max:32'],
        ]);

        $state = TwoFactorChallenge::peek($data['challenge']);
        $user = $state ? User::find($state['user_id']) : null;

        // One message for expired, unknown and tampered alike - a distinct
        // "expired" reply would confirm that a captured challenge id was real.
        if (! $state || ! $user || ! $user->hasTwoFactor()) {
            throw ValidationException::withMessages([
                'code' => 'That challenge has expired. Sign in again.',
            ]);
        }

        // Per ACCOUNT, across challenges. The per-challenge cap (5) alone let
        // anyone holding the password open a fresh challenge every few
        // seconds - about 25 guesses a minute, a coin flip within a week.
        $lockKey = self::twoFactorLockKey($user);
        if (RateLimiter::tooManyAttempts($lockKey, self::TWO_FACTOR_MAX_FAILURES)) {
            $minutes = (int) ceil(RateLimiter::availableIn($lockKey) / 60);

            throw ValidationException::withMessages([
                'code' => "Too many wrong codes. Try again in {$minutes} minute(s), or use a recovery code later.",
            ]);
        }

        $code = trim($data['code']);

        $ok = TwoFactorCodes::looksLikeRecoveryCode($code)
            ? $codes->consumeRecoveryCode($user, $code)
            : $this->consumeTotp($user, $code, $twoFactor);

        if (! $ok) {
            TwoFactorChallenge::fail($data['challenge'], $state);

            app(SecurityLog::class)->record('two_factor.failed', $user, [], $user);

            RateLimiter::hit($lockKey, self::TWO_FACTOR_LOCK_SECONDS);
            if (RateLimiter::attempts($lockKey) === self::TWO_FACTOR_MAX_FAILURES) {
                // Someone has the password. Tell the owner once per lockout.
                app(SecurityLog::class)->record('two_factor.locked', $user, [], $user);
                app(SecurityAlerts::class)->notify($user, 'security.two_factor_locked');
                Log::warning('auth: two-factor locked after repeated wrong codes', ['user_id' => $user->id, 'ip' => $request->ip()]);
            }

            throw ValidationException::withMessages(['code' => 'That code is not valid.']);
        }

        // Claim the challenge itself as well: pulled, not peeked-then-forgotten,
        // so a second request that also got this far finds nothing to finish.
        if (! TwoFactorChallenge::pull($data['challenge'])) {
            throw ValidationException::withMessages([
                'code' => 'That challenge has expired. Sign in again.',
            ]);
        }
        RateLimiter::clear($lockKey);

        // Same rule as the password path: a pause between challenge and code
        // still ends the sign-in.

        $response = $this->completeLogin($user, $request, ['two_factor' => true], $state['remember'] ?? true);

        // Nag when the safety net is nearly gone.
        $remaining = $codes->remaining($user);
        if ($remaining <= 2) {
            $payload = $response->getData(true);
            $payload['recovery_codes_remaining'] = $remaining;
            $response->setData($payload);
        }

        return $response;
    }

    protected function consumeTotp(User $user, string $code, TwoFactor $twoFactor): bool
    {
        // Atomic: a conditional update on the replay guard, so two requests
        // racing with one code cannot both be accepted.
        return app(TwoFactorCodes::class)->consumeTotp($user, $code, $twoFactor);
    }

    /**
     * Start a password reset. Always the same 200, whatever the address: the
     * response must not confirm which emails have accounts. Google-only and
     * purged accounts are skipped silently for the same reason.
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']]);

        $user = User::whereRaw('lower(email) = ?', [mb_strtolower($data['email'])])->first();

        if ($user && $user->password && ! $user->isPurged() && ! $user->isSuspended()
            && ! app(EmailBans::class)->isBanned($user->email)) {
            // The broker throttles repeat requests itself (auth.passwords.users.throttle).
            Password::sendResetLink(['email' => $user->email]);
            app(SecurityLog::class)->record('password.reset_requested', $user, [], $user);
        }

        return response()->json([
            'message' => 'If that address has an account, a reset link is on its way.',
        ]);
    }

    /**
     * Finish a password reset. Every dashboard session is signed out - the
     * person resetting may not be the person holding them.
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $disconnected = [];
        $status = Password::reset($data, function (User $user, string $password) use (&$disconnected) {
            $user->forceFill(['password' => $password])->save();
            $disconnected = CredentialRevoker::revokeOtherSessions($user)['mcp_apps'];

            app(SecurityAlerts::class)->notify($user, 'security.password_changed', vars: [
                'mcp_apps' => implode(', ', $disconnected),
            ]);
            app(SecurityLog::class)->record('password.reset', $user, [], $user);
        });

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => [__($status)]]);
        }

        return response()->json([
            'message' => 'Your password has been reset. Sign in with the new one.',
            'disconnected_ai_apps' => $disconnected,
        ]);
    }

    /**
     * LEGACY: the signed link mailed before verification moved to a code. Kept
     * so a link still sitting in an inbox works until it expires; nothing new
     * links here. `signed` on the route has already checked signature and expiry.
     */
    public function verifyEmail(Request $request, int $id, string $hash): RedirectResponse
    {
        $user = User::find($id);

        abort_if(! $user || $user->isPurged() || ! hash_equals(sha1((string) $user->email), $hash), 403, 'This verification link is not valid.');

        app(EmailVerification::class)->markVerified($user, 'email.verified', $user);

        return redirect()->away(DashboardUrl::to('/?verified=1'));
    }

    /**
     * Mail a fresh code. Also what the verification screen calls on load for an
     * account that predates codes, so the cooldown (not a dedupe key) is the
     * rate limit: a reload inside it sends nothing and says how long to wait.
     */
    public function resendVerification(Request $request, EmailVerification $verification): JsonResponse
    {
        $user = $request->user();

        if ($user->email_verified_at !== null) {
            return response()->json(['message' => 'This address is already verified.', 'sent' => false, 'retry_after' => 0]);
        }

        $result = $verification->issue($user);

        return response()->json([
            'message' => $result['sent']
                ? 'We sent a new code to '.$user->email.'.'
                : 'A code was sent recently. Check your inbox, or wait to request another.',
            ...$result,
        ]);
    }

    /** Enter the emailed code. Throttled per user on the route as well as capped per code. */
    public function confirmVerification(Request $request, EmailVerification $verification): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^\s*\d{6}\s*$/'],
        ], [
            'code.regex' => 'Enter the 6-digit code from the email.',
        ]);

        $user = $request->user();
        $failure = $verification->attempt($user, $data['code']);

        if ($failure !== null) {
            throw ValidationException::withMessages(['code' => match ($failure) {
                'expired' => 'This code has expired. Request a new one.',
                'too_many_attempts' => 'Too many wrong codes. Request a new one, or try again tomorrow if this keeps happening.',
                default => 'That code is not right. Check the email and try again.',
            }]);
        }

        return response()->json(['data' => $this->presentUser($user->fresh())]);
    }

    /** @param array<string, mixed> $meta */
    protected function completeLogin(User $user, Request $request, array $meta = [], bool $remember = true): JsonResponse
    {
        app(SecurityAlerts::class)->newDeviceSignin($user, $request);
        // Actor passed explicitly: nobody is authenticated yet at this point,
        // so the default (auth()->user()) would be null and the row would read
        // as a system action. The person signing in IS the actor.
        app(SecurityLog::class)->record('auth.login', $user, $meta, $user);
        $user->stampLogin($request->ip());

        return $this->tokenResponse($user, 200, $remember);
    }

    /**
     * The person, the account they are acting as, and everything they could
     * switch to.
     *
     * `data` keeps its existing shape - it is still the person - so nothing
     * that already reads it breaks. The account half is additive.
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'data' => $this->presentUser($user),
            'account' => $this->presentAccount($request->account(), $request->membership()),
            'accounts' => $this->presentAccountList($user),
            // Only to a PROVEN address. Anyone can register (or squat) an
            // address an invitation was sent to; until the emailed code is
            // entered, the account must not even learn which team invited it.
            'pending_invitations' => $user->email_verified_at !== null
                ? $this->pendingInvitations($user)
                : [],
        ]);
    }

    /**
     * Live invitations addressed to this person.
     *
     * Surfaced rather than auto-accepted on registration: a stranger could
     * pre-invite an address and have their account silently appear in the new
     * user's switcher. Joining has to be a deliberate act.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function pendingInvitations(User $user): array
    {
        return Invitation::query()
            ->with('account:id,name,avatar')
            ->whereRaw('lower(email) = ?', [mb_strtolower($user->email)])
            ->where('expires_at', '>', now())
            ->get()
            ->map(fn (Invitation $i) => [
                'id' => $i->id,
                'role' => $i->role,
                'expires_at' => $i->expires_at?->toIso8601String(),
                'account' => [
                    'name' => $i->account?->name,
                    'id' => $i->account?->id,
                    'avatar' => $i->account?->avatar,
                ],
            ])
            ->all();
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['data' => true]);
    }

    protected function tokenResponse(User $user, int $status = 200, bool $remember = true): JsonResponse
    {
        $token = DashboardToken::mint($user, $remember);

        return response()->json([
            'token' => $token,
            'user' => $this->presentUser($user),
        ], $status);
    }
}
