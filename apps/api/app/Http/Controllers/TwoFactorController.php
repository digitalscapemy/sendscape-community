<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PresentsUser;
use App\Mail\SecurityAlert;
use App\Models\User;
use App\Services\PlatformMailer;
use App\Services\SecurityLog;
use App\Services\TwoFactor;
use App\Services\TwoFactorCodes;
use App\Support\CredentialRevoker;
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
     * The asymmetry is deliberate. A Google-only account has no password to
     * re-enter, so turning protection ON accepts the session alone - that is
     * safe. Turning it OFF, or revealing the recovery codes, never is: those
     * demand a valid TOTP or recovery code instead.
     */
    protected function confirmIdentity(Request $request, User $user, bool $requireCode): void
    {
        if (! is_null($user->password)) {
            $request->validate(['current_password' => ['required', 'current_password:sanctum']]);

            return;
        }

        if (! $requireCode) {
            return;
        }

        $data = $request->validate(['code' => ['required', 'string', 'max:32']]);

        if (! $this->consumeAnyCode($user, $data['code'])) {
            throw ValidationException::withMessages(['code' => 'That code is not valid.']);
        }
    }

    /** A TOTP or a recovery code, for password-less accounts. */
    protected function consumeAnyCode(User $user, string $code): bool
    {
        $code = trim($code);

        if (str_contains($code, '-')) {
            return app(TwoFactorCodes::class)->consumeRecoveryCode($user, $code);
        }

        $step = app(TwoFactor::class)->verify(
            (string) $user->two_factor_secret,
            $code,
            $user->two_factor_last_timestep
        );

        if ($step === null) {
            return false;
        }

        $user->forceFill(['two_factor_last_timestep' => $step])->save();

        return true;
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
