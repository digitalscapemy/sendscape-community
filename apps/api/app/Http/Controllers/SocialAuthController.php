<?php

namespace App\Http\Controllers;

use App\Contracts\SignupGuard;
use App\Events\AccountRegistered;
use App\Models\Membership;
use App\Models\User;
use App\Rules\NotDisposableEmail;
use App\Services\DomainBlocklist;
use App\Services\EmailBans;
use App\Services\EmailVerification;
use App\Services\PolicyAcceptances;
use App\Services\SecurityLog;
use App\Services\SocialAuthConfig;
use App\Support\Signups;
use App\Support\SocialExchange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Contracts\User as SocialiteUser;

/**
 * The OAuth sign-in flow shared by every provider (Google, GitHub).
 *
 * Every rail lives here once - ban list, disposable/blocked email, the
 * no-takeover rule for password accounts, suspension, 2FA, referral and promo
 * attribution - so adding a provider can never be the way around one of them.
 * A subclass only names its config and the users column holding its id.
 */
abstract class SocialAuthController extends Controller
{
    public function __construct(protected SocialAuthConfig $config) {}

    /** users column holding this provider's account id, e.g. "google_id". */
    abstract protected function idColumn(): string;

    protected function key(): string
    {
        return $this->config->key();
    }

    /**
     * The provider's address, but only when the provider vouches that its
     * owner proved it. Matching or creating an account on an UNVERIFIED
     * address is an account takeover: anyone can type someone else's email
     * into a provider account. Fails closed - a provider that does not
     * override this never matches or creates by email at all.
     */
    protected function verifiedEmail(SocialiteUser $social): ?string
    {
        return null;
    }

    /**
     * Redirect the browser to the provider's consent screen (stateless API
     * flow). 404 when the integration is off - the feature simply is not
     * offered.
     */
    public function redirect(Request $request): JsonResponse
    {
        abort_unless($this->config->available(), 404, ucfirst($this->key()).' sign-in is not enabled.');

        // A random value the SPA generated and kept in sessionStorage. Its
        // hash rides in the encrypted state, and the one-time code the
        // callback hands back is only redeemable together with it - so a
        // callback URL from someone else's flow cannot sign this browser in
        // (login CSRF). See SocialExchange.
        $nonce = $request->query('nonce');
        if (! is_string($nonce) || ! preg_match(SocialExchange::NONCE_PATTERN, $nonce)) {
            return response()->json(['message' => 'Reload the page and try again.'], 422);
        }

        $provider = $this->config->provider()->stateless();

        // Carry a referral code through the round trip. The provider echoes
        // `state` back verbatim, and stateless() means Socialite does not use
        // the field itself, so it is free for us.
        //
        // Why not a cookie: this app is token-based and sends no cookies
        // anywhere, so a cookie here would need withCredentials plus a CORS
        // Allow-Credentials change - real architecture, and a new CSRF
        // surface, for a marketing tag.
        // A promo code (?promo= / claim link) rides along the same way.
        // Only the "Sign up with ..." buttons on the register page send
        // intent=signup. Without it the callback signs in existing accounts
        // only and never creates one, so "Continue with Google" on the login
        // page cannot be a back door into signup.
        $signup = $request->query('intent') === 'signup';

        $state = $this->packReferralState($request->query('ref'), $request->query('promo'), $request->query('attr'), $signup, $nonce);
        if (! $state) {
            return response()->json(['message' => 'Sign-in is temporarily unavailable. Try again shortly.'], 503);
        }

        $provider = $provider->with(['state' => $state]);

        $url = $provider->redirect()->getTargetUrl();

        return response()->json(['url' => $url]);
    }

    /**
     * Handle the provider's callback: find or create the user, then bounce
     * back to the SPA with a one-time exchange code (never a token - see
     * SocialExchange).
     */
    public function callback(Request $request): RedirectResponse
    {
        $frontend = rtrim(config('app.frontend_url'), '/');
        $key = $this->key();
        $column = $this->idColumn();

        // A browser navigation, not an API call - if the integration was
        // disabled mid-flow, land on the login page instead of raw JSON.
        if (! $this->config->available()) {
            return redirect()->away("{$frontend}/login?error={$key}-unavailable");
        }

        // The state is mandatory: it carries the nonce that binds this flow
        // to the browser that started it. Missing, forged or older than
        // 15 minutes = start again (checked before the provider round trip).
        $state = $this->unpackState($request->query('state'));
        if ($state['nonce'] === null) {
            return redirect()->away("{$frontend}/login?error=session-expired");
        }

        $social = $this->config->provider()->stateless()->user();
        $email = $this->verifiedEmail($social);

        // Match on the strong identifier (the provider's account id) first -
        // this is always a safe login for a returning user.
        $user = User::where($column, (string) $social->getId())->first();

        // GitHub hands back null when the account has no primary, VERIFIED
        // address. Without one there is nothing safe to create or match an
        // account on, so only a returning id match may continue.
        // Google says so outright when the address is unverified.
        if (! $user && ! $email) {
            return redirect()->away("{$frontend}/login?error=".($social->getEmail() ? 'email-unverified' : 'email-missing'));
        }

        // A banned address may neither create an account nor adopt one. Checked
        // before either branch so neither can be the way around it.
        if (! $user && app(EmailBans::class)->isBanned($email)) {
            return redirect()->away("{$frontend}/login?error=account-banned");
        }

        if (! $user) {
            $existingByEmail = User::where('email', $email)->first();

            if ($existingByEmail) {
                // An account already owns this email. Adopting it for social
                // sign-in is only safe when it has NO password: a password-
                // holding account matched purely by email could have been
                // pre-registered by an attacker, and silently linking would drop
                // the real owner into the attacker's account (account
                // takeover). Refuse and send them to log in with their password.
                if ($existingByEmail->password) {
                    return redirect()->away("{$frontend}/login?error=email-in-use");
                }

                $existingByEmail->forceFill([
                    $column => (string) $social->getId(),
                    'avatar' => $existingByEmail->avatar ?: $social->getAvatar(),
                ])->save();
                // Deliberately NOT marked verified: social sign-in goes through
                // the emailed code like every other signup (spam accounts were
                // arriving through this door too). The dashboard gate asks for one.

                $user = $existingByEmail;
            } else {
                // One person, one email. Never linked to the matching account:
                // a +tag on a custom domain may be a different mailbox.
                if (User::where('email_canonical', EmailBans::normalize($email))->exists()) {
                    return redirect()->away("{$frontend}/login?error=email-in-use");
                }

                // No account yet and the person came from the login page:
                // send them to create one instead of silently signing them up.
                if (! $state['signup']) {
                    return redirect()->away("{$frontend}/register?error=no-account");
                }

                if (! Signups::allows($email)) {
                    return redirect()->away("{$frontend}/login?error=signups-closed");
                }

                // Same bar as the register form. Without this the OAuth route
                // is simply the way around it.
                if (NotDisposableEmail::isDisposableEmail($email)
                    || app(DomainBlocklist::class)->isBlockedEmail($email)) {
                    return redirect()->away("{$frontend}/login?error=email-not-accepted");
                }

                $user = new User([
                    'name' => $social->getName() ?: $social->getNickname() ?: 'User',
                    'email' => $email,
                    $column => (string) $social->getId(),
                    'avatar' => $social->getAvatar(),
                ]);
                // email_verified_at stays null: a social signup proves the
                // address with the emailed code like the register form does.
                $user->signup_ip = $request->ip();
                $user->save();

                // Every account owns itself. Written here as well as in
                // register() so a social-first signup is not left without the
                // seat the resolver expects.
                Membership::createOwner($user);

                // The Google/GitHub buttons sit under "By continuing you agree
                // to the Terms and the Acceptable Use Policy" (Register.jsx).
                // Context says HOW they agreed; the per-domain checkbox is the
                // explicit tick that matters before anything can be sent.
                app(PolicyAcceptances::class)->record($user, $user, 'register', $request, null, ['terms', 'aup']);

                // Mirrors register(). Without it a social-created account left
                // no account.created row at all, so the security ledger showed
                // logins for accounts that appeared to have never been made.
                app(SecurityLog::class)->record('account.created', $user, ['via' => $key], $user);

                app(SignupGuard::class)->registered($user);
                app(EmailVerification::class)->issue($user);

                // Attribution happens ONLY on this branch - a brand-new
                // account. A returning id match is an existing customer, and
                // the email-adoption branch above is an existing account too;
                // letting either be attributed would hand an affiliate
                // commission on someone they did not bring in.
                event(new AccountRegistered($user, $request, $key, [
                    'referral_code' => $state['ref'],
                    'promo' => $state['promo'],
                    'attribution' => $state['attr'],
                ]));

                // Tells the SPA this sign-in CREATED the account, so the ad
                // pixels fire their registration event once, here and only here.
                $isNew = true;
            }
        }

        // Signing in (2FA, ledger, token) happens when the SPA redeems the
        // code - SocialExchangeController - in the browser holding the nonce.
        $code = SocialExchange::issue($user, $state['nonce'], $key, $isNew ?? false);

        return redirect()->away("{$frontend}/auth/callback?code={$code}");
    }

    /**
     * Encrypt the referral and/or promo code into an opaque state blob.
     * Encryption buys tamper-evidence (the value is echoed by a third party
     * before we trust it) and the timestamp bounds replay of a leaked
     * consent URL.
     */
    protected function packReferralState(?string $ref, ?string $promo = null, mixed $attr = null, bool $signup = false, ?string $nonce = null): ?string
    {
        // Bounded only: the AccountRegistered listeners normalise and
        // sanitise each hint on the way back (and refuse junk silently).
        $code = self::boundedHint($ref, 32);
        $promo = self::boundedHint($promo, 64);
        $attr = self::boundedHint($attr, 3000);

        if ($code === null && $promo === null && $attr === null && ! $signup && $nonce === null) {
            return null;
        }

        try {
            return Crypt::encryptString(json_encode(array_filter(['ref' => $code, 'promo' => $promo, 'attr' => $attr ?: null, 'signup' => $signup ?: null, 'nonce' => $nonce !== null ? SocialExchange::hashNonce($nonce) : null]) + ['at' => now()->timestamp]));
        } catch (\Throwable $e) {
            // A referral tag is never worth failing sign-in over.
            Log::warning('affiliate: could not pack referral state', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Nulls for anything absent, tampered with, or older than 15 min.
     *
     * `nonce` is the HASH of the SPA's nonce, null when absent.
     *
     * @return array{ref: ?string, promo: ?string, attr: string|array|null, signup: bool, nonce: ?string}
     */
    protected function unpackState(?string $state): array
    {
        $none = ['ref' => null, 'promo' => null, 'attr' => null, 'signup' => false, 'nonce' => null];

        if (! $state) {
            return $none;
        }

        try {
            $payload = json_decode(Crypt::decryptString($state), true);
        } catch (\Throwable $e) {
            // Includes a forged or truncated state - a silent no-op by design.
            return $none;
        }

        if (! is_array($payload) || ! isset($payload['at']) || now()->timestamp - (int) $payload['at'] > 900) {
            return $none;
        }

        return [
            'ref' => isset($payload['ref']) ? (string) $payload['ref'] : null,
            'promo' => isset($payload['promo']) ? (string) $payload['promo'] : null,
            'attr' => is_string($payload['attr'] ?? null) || is_array($payload['attr'] ?? null) ? $payload['attr'] : null,
            'signup' => ($payload['signup'] ?? false) === true,
            'nonce' => is_string($payload['nonce'] ?? null) && $payload['nonce'] !== '' ? $payload['nonce'] : null,
        ];
    }

    /** A trimmed signup hint at most $max bytes long, null for anything else. */
    protected static function boundedHint(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' || strlen($value) > $max ? null : $value;
    }
}
