<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PresentsUser;
use App\Mail\SecurityAlert;
use App\Models\User;
use App\Services\PlatformMailer;
use App\Services\SecurityAlerts;
use App\Services\SecurityLog;
use App\Services\TwoFactor;
use App\Services\TwoFactorCodes;
use App\Support\CredentialRevoker;
use App\Support\DashboardToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Two-factor enrollment and management.
 *
 * Its own controller rather than more methods on SettingsController, which is
 * already the widest surface in the app. Every route here is throttled like
 * updatePassword and destroyAccount, and for the same reason: they validate
 * current_password, which makes an unthrottled route a password oracle for
 * anyone holding a stolen token.
 */
class TwoFactorController extends Controller
{
    use PresentsUser;

    /**
     * Begin enrollment: mint a secret and show the QR.
     *
     * 409 when 2FA is already confirmed - you must disable first. Without that
     * guard, someone who has hijacked a session could silently swap the secret
     * for their own and lock the owner out.
     */
    public function store(Request $request, TwoFactor $twoFactor): JsonResponse
    {
        $user = $request->user();

        abort_if($user->hasTwoFactor(), 409, 'Two-factor authentication is already on. Turn it off first.');

        $this->confirmIdentity($request, $user, requireCode: false);

        $secret = $twoFactor->generateSecret();

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => null,
            'two_factor_last_timestep' => null,
        ])->save();

        $url = $twoFactor->otpauthUrl($user, $secret);

        return response()->json(['data' => [
            'secret' => $secret,
            'otpauth_url' => $url,
            'qr' => $twoFactor->qrDataUri($url),
        ]]);
    }

    /** Finish enrollment by proving the authenticator actually works. */
    public function confirm(Request $request, TwoFactor $twoFactor): JsonResponse
    {
        $user = $request->user();

        abort_if($user->hasTwoFactor(), 409, 'Two-factor authentication is already on.');
        abort_if(blank($user->two_factor_secret), 409, 'Start the setup again - there is nothing to confirm.');

        $data = $request->validate(['code' => ['required', 'string', 'max:32']]);

        $step = $twoFactor->verify($user->two_factor_secret, $data['code']);

        if ($step === null) {
            throw ValidationException::withMessages(['code' => 'That code is not valid.']);
        }

        $codes = $twoFactor->recoveryCodes();

        $user->forceFill([
            'two_factor_confirmed_at' => now(),
            'two_factor_last_timestep' => $step,
            'two_factor_recovery_codes' => $codes,
        ])->save();

        // Turning 2FA on should evict anyone already holding a session that
        // predates it - that is the whole point of switching it on.
        CredentialRevoker::revokeOtherSessions($user, optional($user->currentAccessToken())->id);

        $this->notify($user, 'security.two_factor_enabled');

        return response()->json([
            'data' => $this->presentUser($user),
            'recovery_codes' => $codes,
        ]);
    }

    /** Show the existing codes again. Identity required. */
    public function recoveryCodes(Request $request, TwoFactor $twoFactor): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasTwoFactor(), 409, 'Two-factor authentication is not on.');

        $this->confirmIdentity($request, $user, requireCode: true);

        // Codes on screen are as good as a second factor, so the owner is told,
        // like a replacement. The ledger keeps its own event name.
        app(SecurityLog::class)->record('two_factor.codes_viewed', $user);
        app(SecurityAlerts::class)->notify($user, 'security.two_factor_codes_viewed');

        return response()->json(['recovery_codes' => $user->two_factor_recovery_codes ?? []]);
    }

    public function regenerateRecoveryCodes(Request $request, TwoFactor $twoFactor): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasTwoFactor(), 409, 'Two-factor authentication is not on.');

        $this->confirmIdentity($request, $user, requireCode: true);

        $codes = $twoFactor->recoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $codes])->save();

        $this->notify($user, 'security.two_factor_codes_regenerated');

        return response()->json(['recovery_codes' => $codes]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasTwoFactor(), 409, 'Two-factor authentication is not on.');

        $this->confirmIdentity($request, $user, requireCode: true);

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_timestep' => null,
        ])->save();

        $this->notify($user, 'security.two_factor_disabled');

        return response()->json(['data' => $this->presentUser($user)]);
    }

    /**
     * Prove the caller is the account owner, not just a session holder.
     *
     * Turning protection ON (requireCode false): a password account re-enters
     * its password; a password-less (Google/GitHub-only) account has none, so
     * it must have signed in through its provider moments ago
     * (DashboardToken::signedInRecently) - otherwise a long-lived or stolen
     * session could bind its own authenticator and lock the owner out.
     *
     * Turning it OFF, or revealing/replacing the recovery codes (requireCode
     * true), ALSO demands a valid TOTP or recovery code - for password accounts
     * on top of the password, since a phished password plus a session must not
     * be enough to strip the second factor.
     */
    protected function confirmIdentity(Request $request, User $user, bool $requireCode): void
    {
        $rules = [];

        if (! is_null($user->password)) {
            $rules['current_password'] = ['required', 'current_password:sanctum'];
        }

        if ($requireCode) {
            $rules['code'] = ['required', 'string', 'max:32'];
        }

        if (is_null($user->password) && ! $requireCode) {
            abort_unless(
                DashboardToken::signedInRecently($user),
                403,
                'For your security, sign out and sign in again with Google or GitHub, then try again within '
                    .DashboardToken::RECENT_SIGNIN_MINUTES.' minutes.'
            );

            return;
        }

        // Password is checked before the code is spent, so a wrong password
        // never burns a recovery code.
        $data = $request->validate($rules);

        if ($requireCode && ! $this->consumeAnyCode($user, $data['code'])) {
            throw ValidationException::withMessages(['code' => 'That code is not valid.']);
        }
    }

    /** A TOTP or a recovery code, spent atomically (TwoFactorCodes). */
    protected function consumeAnyCode(User $user, string $code): bool
    {
        $code = trim($code);
        $codes = app(TwoFactorCodes::class);

        if (TwoFactorCodes::looksLikeRecoveryCode($code)) {
            return $codes->consumeRecoveryCode($user, $code);
        }

        return $codes->consumeTotp($user, $code, app(TwoFactor::class));
    }

    /**
     * @param  string  $event  A security.* catalogue key. Always sent - there
     *                         is no preference column for the category, so a
     *                         change to how the account is protected can never
     *                         be silenced.
     */
    protected function notify(User $user, string $event): void
    {
        app(SecurityLog::class)->record($event, $user);
        app(PlatformMailer::class)->send($user, $event, new SecurityAlert($user, $event));
    }
}
