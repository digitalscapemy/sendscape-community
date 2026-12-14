<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PresentsUser;
use App\Services\AccountPurger;
use App\Services\SecurityAlerts;
use App\Services\SecurityLog;
use App\Support\AccountHooks;
use App\Support\AccountTime;
use App\Support\CredentialRevoker;
use App\Support\DashboardToken;
use App\Support\NotificationCatalog;
use App\Support\QuotaTimezone;
use App\Support\Timezones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SettingsController extends Controller
{
    use PresentsUser;

    /**
     * The account's email preferences.
     *
     * They already ride along on every presentUser() response, so the Settings
     * page never needs this - it exists for a caller that holds only a token.
     */
    public function notifications(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->presentUser($request->user())]);
    }

    /**
     * Flip one preference category.
     *
     * One endpoint with a validated key rather than three near-identical
     * routes, following the PATCH /billing/auto-renew shape. `security` is not
     * in the toggleable list, so the locked row in the UI is enforced here too
     * and not merely rendered - a hand-rolled request cannot silence a
     * security alert.
     */
    public function updateNotifications(Request $request): JsonResponse
    {
        $data = $request->validate([
            'key' => ['required', 'string', Rule::in(NotificationCatalog::toggleableCategories())],
            'enabled' => ['required', 'boolean'],
        ]);

        $user = $request->user();
        $enabled = (bool) $data['enabled'];

        $attributes = [NotificationCatalog::columnFor($data['key']) => $enabled];

        // Consent has to be demonstrable under PDPA, so the newsletter flag
        // never moves without a timestamped record of which way and when.
        if ($data['key'] === 'product_news') {
            $attributes += $enabled
                ? ['newsletter_consent_at' => now(), 'newsletter_consent_ip' => $request->ip()]
                : ['newsletter_unsubscribed_at' => now()];
        }

        // forceFill, never update(): these columns are deliberately absent
        // from $fillable so no payload can reach them by mass assignment.
        $user->forceFill($attributes)->save();

        return response()->json(['data' => $this->presentUser($user)]);
    }

    /** The timezone picker's options, built from PHP's own tzdata. */
    public function timezones(): JsonResponse
    {
        // Changes at most when the tzdata package does.
        $options = Cache::remember('timezones:v1', now()->addDay(), fn () => Timezones::options());

        return response()->json(['data' => $options]);
    }

    /**
     * Display preferences: which zone dates render in, and 12h or 24h.
     *
     * DISPLAY ONLY. Nothing here changes when a quota resets, when
     * billing:process runs, or how the superadmin "today" figures are counted -
     * those stay on the app timezone. See the migration for the full rule.
     */
    public function updatePreferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            // Validated against the same list the picker was built from, so a
            // value the form offered can never be rejected here.
            'timezone' => ['required', 'string', Rule::in(Timezones::all())],
            'time_format' => ['required', Rule::in(['12', '24'])],
        ]);

        $user = $request->user();
        $before = ['timezone' => $user->timezone, 'time_format' => $user->time_format];

        // forceFill: these are self-serviceable but deliberately absent from
        // $fillable, so the profile endpoint cannot reach them by accident.
        $user->forceFill($data)->save();
        // API/webhook timestamps follow the owner's zone - drop the memo.
        AccountTime::forget($user->id);

        app(SecurityLog::class)->record('preferences.updated', $user, [
            'from' => $before,
            'to' => $data,
        ]);

        return response()->json(['data' => $this->presentUser($user)]);
    }

    /**
     * Countries and their zones for the quota popup ("country first, the
     * timezone follows"). `suggested` is the country of the browser's zone
     * (?zone=), so the popup opens on the right country. Country NAMES are
     * the browser's job (Intl.DisplayNames) - no intl extension needed here.
     */
    public function countries(Request $request): JsonResponse
    {
        $map = Cache::remember('timezones:countries:v1', now()->addDay(), fn () => Timezones::byCountry());
        $zone = $request->query('zone');

        return response()->json([
            'data' => collect($map)->map(fn ($entry, $code) => ['code' => $code] + $entry)->values(),
            'suggested' => is_string($zone) && in_array($zone, Timezones::all(), true) ? Timezones::countryOf($zone) : null,
        ]);
    }

    /**
     * Confirm the country and daily-quota timezone - ONCE. Accounts created
     * before it was captured at signup (and Google signups) get a required
     * popup that posts here; once set, only an operator can change it (409
     * here), because a zone you can keep editing is a fresh day of quota on
     * demand. The zone must belong to the confirmed country.
     */
    public function setQuotaTimezone(Request $request): JsonResponse
    {
        $data = $request->validate([
            'country' => ['required', 'string', 'size:2', Rule::in(array_keys(Timezones::byCountry()))],
            'timezone' => ['required', 'string', Rule::in(Timezones::all())],
        ]);

        if (! Timezones::inCountry($data['timezone'], $data['country'])) {
            throw ValidationException::withMessages(['timezone' => 'Pick a timezone in the country you chose.']);
        }

        $user = $request->user();

        if ($user->quota_timezone !== null) {
            return response()->json([
                'error' => 'quota_timezone_locked',
                'message' => 'Your quota timezone is already set. Contact support to change it.',
            ], 409);
        }

        QuotaTimezone::assign($user, $data['timezone'], $data['country']);

        app(SecurityLog::class)->record('quota_timezone.set', $user, ['to' => $data['timezone'], 'country' => $data['country']]);

        return response()->json(['data' => $this->presentUser($user)]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $user = $request->user();

        // Only the name is self-serviceable; email is immutable for now and
        // plan/limits/is_superadmin are operator-controlled.
        $was = $user->name;
        $user->update(['name' => $data['name']]);

        if ($was !== $data['name']) {
            app(SecurityLog::class)->record('profile.updated', $user, [
                'from' => $was,
                'to' => $data['name'],
            ]);
        }

        return response()->json(['data' => $this->presentUser($user)]);
    }

    public function updateAvatar(Request $request): JsonResponse
    {
        // The client resizes to 256px (<100KB) before uploading; anything
        // tripping these gates is a bypass, not a normal user. max:200000
        // chars of base64 decodes to at most ~146KB.
        $data = $request->validate([
            'avatar' => ['required', 'string', 'max:200000', 'regex:#^data:image/(jpeg|png|webp);base64,#'],
        ]);

        [, $encoded] = explode(',', $data['avatar'], 2);
        $binary = base64_decode($encoded, strict: true);

        // getimagesizefromstring is ext/standard (no GD needed) - it proves the
        // bytes are a real decodable image, not garbage behind a valid prefix.
        $info = $binary === false ? false : @getimagesizefromstring($binary);

        if (
            $info === false
            || ! in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)
            || $info[0] > 1024
            || $info[1] > 1024
        ) {
            throw ValidationException::withMessages([
                'avatar' => "That doesn't look like a valid image.",
            ]);
        }

        // Store a re-normalized data URL built from the validated bytes, so the
        // DB never holds anything we didn't decode ourselves. Coexists with the
        // Google https:// avatar URLs already in this column.
        $user = $request->user();
        $user->update(['avatar' => 'data:'.$info['mime'].';base64,'.base64_encode($binary)]);

        return response()->json(['data' => $this->presentUser($user)]);
    }

    public function destroyAvatar(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->update(['avatar' => null]);

        return response()->json(['data' => $this->presentUser($user)]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $user = $request->user();

        $rules = ['password' => ['required', 'string', 'min:8', 'confirmed']];

        // Google/GitHub-only accounts have no password yet - this is their
        // "set password" path, so there is nothing current to confirm. A first
        // password is a NEW way in, though, so a long-lived or stolen session
        // must not be able to add one: the session has to be a fresh sign-in
        // through the provider (the step-up such an account can perform).
        if (! is_null($user->password)) {
            $rules['current_password'] = ['required', 'current_password:sanctum'];
        } else {
            abort_unless(
                DashboardToken::signedInRecently($user),
                403,
                'For your security, sign out and sign in again with Google or GitHub, then set your password within '
                    .DashboardToken::RECENT_SIGNIN_MINUTES.' minutes.'
            );
        }

        $data = $request->validate($rules);

        // Captured before the write: "set" and "changed" are different events,
        // and after the update there is no way to tell them apart.
        $hadPassword = ! is_null($user->password);

        $user->update(['password' => $data['password']]);

        // Sign out every other dashboard session. Customer API keys and SMTP
        // credentials live in their own tables, so sending is unaffected.
        // currentAccessToken() is a TransientToken (no id) under actingAs.
        $disconnected = CredentialRevoker::revokeOtherSessions($user, optional($user->currentAccessToken())->id)['mcp_apps'];

        // Always sent. If this was not the account owner, this email is the
        // only thing that tells them.
        app(SecurityAlerts::class)->notify($user, 'security.password_changed', vars: [
            'mcp_apps' => implode(', ', $disconnected),
        ]);
        app(SecurityLog::class)->record(
            $hadPassword ? 'password.changed' : 'password.set',
            $user
        );

        return response()->json([
            'data' => $this->presentUser($user),
            'disconnected_ai_apps' => $disconnected,
        ]);
    }

    /**
     * Delete the customer's own account. Immediate and irreversible: there is
     * no grace period, so the gates here are the whole safety mechanism -
     * typing the exact email address, plus re-entering the password.
     */
    public function destroyAccount(Request $request, AccountPurger $purger): JsonResponse
    {
        $user = $request->user();

        // An operator deleting themselves could lock the platform out of its
        // own superadmin panel - that has to go through the CLI instead.
        abort_if($user->is_superadmin, 403, 'Superadmin accounts cannot be deleted from the dashboard.');

        // A paused account deleting itself and re-registering the same address
        // would come back with a clean reputation history - the escape hatch
        // from the kill switch that AccountPurger documents. Operators delete
        // paused accounts from the CLI if it is ever warranted.
        abort_if($user->is_paused, 403, 'Paused accounts cannot be deleted from the dashboard. Contact support.');

        // Edition-owned reasons to refuse (Cloud: unpaid affiliate commission
        // that the purge would forfeit), sent somewhere they can be handled
        // properly, the same way the superadmin guard above does.
        foreach (AccountHooks::all() as $hook) {
            if ($reason = $hook->deletionBlocker($user)) {
                abort(403, $reason);
            }
        }

        $rules = ['confirmation' => ['required', 'string']];

        // Same shape as updatePassword: Google-only accounts have no password
        // to re-enter, so requiring one would lock them out of deleting.
        if (! is_null($user->password)) {
            $rules['current_password'] = ['required', 'current_password:sanctum'];
        }

        $data = $request->validate($rules);

        // Case-insensitive: the address is a confirmation gesture, not a secret,
        // and mail is case-insensitive in practice.
        if (strcasecmp(trim($data['confirmation']), $user->email) !== 0) {
            throw ValidationException::withMessages([
                'confirmation' => "That doesn't match your email address.",
            ]);
        }

        $purger->purge($user);

        // Deliberately not presentUser() - the account this would describe no
        // longer exists. The caller's own token died inside the purge.
        return response()->json(['data' => true]);
    }
}
