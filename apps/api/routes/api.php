<?php

use App\Http\Controllers\ApiKeyController;
use App\Http\Controllers\AppealController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\AutomationController;
use App\Http\Controllers\AutomationRunController;
use App\Http\Controllers\BounceController;
use App\Http\Controllers\BroadcastController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\ContactGroupController;
use App\Http\Controllers\DomainBimiController;
use App\Http\Controllers\DomainController;
use App\Http\Controllers\DomainInboundController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\FastLaneController;
use App\Http\Controllers\GithubAuthController;
use App\Http\Controllers\GoogleAuthController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\InboundEmailController;
use App\Http\Controllers\Internal\SmtpRelayController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\McpConnectionController;
use App\Http\Controllers\OverviewController;
use App\Http\Controllers\PlatformUnsubscribeController;
use App\Http\Controllers\PolicyNoticeController;
use App\Http\Controllers\SecurityEventController;
use App\Http\Controllers\SegmentController;
use App\Http\Controllers\SendingControlsController;
use App\Http\Controllers\SendLogController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SmtpCredentialController;
use App\Http\Controllers\SocialExchangeController;
use App\Http\Controllers\StatsController;
use App\Http\Controllers\Superadmin\AnnouncementController as SuperadminAnnouncementController;
use App\Http\Controllers\Superadmin\AppealController as SuperadminAppealController;
use App\Http\Controllers\Superadmin\BanController as SuperadminBanController;
use App\Http\Controllers\Superadmin\BlockedDomainController as SuperadminBlockedDomainController;
use App\Http\Controllers\Superadmin\BroadcastController as SuperadminBroadcastController;
use App\Http\Controllers\Superadmin\DeliveryHealthController as SuperadminDeliveryHealthController;
use App\Http\Controllers\Superadmin\DisposableDomainController as SuperadminDisposableDomainController;
use App\Http\Controllers\Superadmin\DomainCleanupController;
use App\Http\Controllers\Superadmin\EmailMetricsController as SuperadminEmailMetricsController;
use App\Http\Controllers\Superadmin\EmailTemplateController as SuperadminEmailTemplateController;
use App\Http\Controllers\Superadmin\FastLaneRequestController;
use App\Http\Controllers\Superadmin\IntegrationController as SuperadminIntegrationController;
use App\Http\Controllers\Superadmin\PolicyController as SuperadminPolicyController;
use App\Http\Controllers\Superadmin\RegionController;
use App\Http\Controllers\Superadmin\SendLogController as SuperadminSendLogController;
use App\Http\Controllers\Superadmin\SendStreamController as SuperadminSendStreamController;
use App\Http\Controllers\Superadmin\SesAccountController;
use App\Http\Controllers\Superadmin\StatsController as SuperadminStatsController;
use App\Http\Controllers\Superadmin\SuppressionController as SuperadminSuppressionController;
use App\Http\Controllers\Superadmin\UserController as SuperadminUserController;
use App\Http\Controllers\Superadmin\UserDomainController as SuperadminUserDomainController;
use App\Http\Controllers\Superadmin\UserRestrictionController as SuperadminUserRestrictionController;
use App\Http\Controllers\SuppressionController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TwoFactorController;
use App\Http\Controllers\UnsubscribeController;
use App\Http\Controllers\WebhookEndpointController;
use App\Http\Controllers\Webhooks\SnsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public (no auth)
|--------------------------------------------------------------------------
*/

// Policies in force + the live kill-switch thresholds, read by the public
// policy pages so the numbers on them can never drift from enforcement.
Route::get('/policies', [HealthController::class, 'publicPolicies']);

// Marketing unsubscribe (token-authenticated, throttled). The one-click URL
// is what broadcast List-Unsubscribe headers point at (RFC 8058).
Route::middleware('throttle:unsubscribe')->group(function () {
    Route::get('/unsubscribe/{token}', [UnsubscribeController::class, 'show']);
    Route::post('/unsubscribe/{token}', [UnsubscribeController::class, 'unsubscribe']);
    Route::match(['get', 'post'], '/unsubscribe/{token}/one-click', [UnsubscribeController::class, 'oneClick']);
});

// Public preview of a team invitation, so the accept page can render before
// the invitee signs in - or before they have an account at all.
Route::get('/invitations/{token}', [InvitationController::class, 'show'])
    ->middleware('throttle:30,1');

// BIMI sender logos, fetched by inbox providers. The token is unguessable and
// the SVG was validated as SVG Tiny PS (no scripts) on upload.
Route::get('/bimi/{token}.svg', [DomainBimiController::class, 'logo'])
    ->where('token', '[A-Za-z0-9]{40}');

// Unsubscribe from SENDSCAPE'S OWN product email. A separate prefix,
// controller and token column from /unsubscribe above, which is the customer's
// audience surface - the two must never reach each other's state. Reuses the
// same IP-keyed limiter rather than adding a near-identical one.
Route::middleware('throttle:unsubscribe')->prefix('email-preferences')->group(function () {
    Route::get('/{token}', [PlatformUnsubscribeController::class, 'show']);
    Route::post('/{token}', [PlatformUnsubscribeController::class, 'unsubscribe']);
    Route::match(['get', 'post'], '/{token}/one-click', [PlatformUnsubscribeController::class, 'oneClick']);
    // Policy-update emails only (the link in that email): the dashboard
    // notice tells the account instead.
    Route::post('/{token}/policy-updates', [PlatformUnsubscribeController::class, 'stopPolicyUpdates']);
});

/*
|--------------------------------------------------------------------------
| Auth (dashboard)
|--------------------------------------------------------------------------
*/
Route::prefix('auth')->group(function () {
    Route::get('/config', [AuthController::class, 'config']);
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:auth');
    // Reset flow. throttle:auth keys on the email field, which both carry.
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:auth');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:auth');
    // LEGACY signed link from before verification moved to an emailed code -
    // kept only so links already in inboxes still work until they expire.
    Route::get('/verify-email/{id}/{hash}', [AuthController::class, 'verifyEmail'])
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');
    // Public by design: the caller holds no token yet. A challenge id is not a
    // credential - it authenticates nothing on its own and is accepted by this
    // one route only.
    Route::post('/two-factor-challenge', [AuthController::class, 'twoFactorChallenge'])
        ->middleware('throttle:two-factor');
    // Throttled because the callback is an account-creation route, not just a
    // login one - unthrottled it was the way around throttle:register.
    Route::get('/google/redirect', [GoogleAuthController::class, 'redirect'])->middleware('throttle:oauth');
    Route::get('/google/callback', [GoogleAuthController::class, 'callback'])->middleware('throttle:oauth');
    Route::get('/github/redirect', [GithubAuthController::class, 'redirect'])->middleware('throttle:oauth');
    Route::get('/github/callback', [GithubAuthController::class, 'callback'])->middleware('throttle:oauth');
    // The SPA redeems the callback's one-time code here, with the nonce only
    // the tab that started the flow holds (login CSRF; no token in URLs).
    Route::post('/social/exchange', SocialExchangeController::class)->middleware('throttle:oauth');

    // Reachable while SUSPENDED: a suspended account signs in to a limited
    // mode (health + appeals only), and the SPA learns that from /auth/me.
    Route::middleware(['auth:sanctum'])->group(function () {
        // account:lenient - this is the endpoint the SPA calls to learn which
        // accounts it may act as, so it has to answer even when the stored
        // selection was revoked a second ago. It falls back to the personal
        // account and lets the client redirect.
        Route::get('/me', [AuthController::class, 'me'])->middleware('account:lenient');
        Route::post('/logout', [AuthController::class, 'logout']);
    });

    Route::middleware(['auth:sanctum', 'not.suspended'])->group(function () {
        // The verification screen's two calls. Deliberately OUTSIDE verified.email
        // - they are how an account gets through it. Resend is cooled down per
        // user in EmailVerification as well; confirm caps attempts per code.
        Route::post('/resend-verification', [AuthController::class, 'resendVerification'])->middleware('throttle:6,1');
        Route::post('/verify-email', [AuthController::class, 'confirmVerification'])->middleware('throttle:10,1');
    });
});

/*
|--------------------------------------------------------------------------
| Dashboard API (authenticated via Sanctum token)
|--------------------------------------------------------------------------
|
| Split in two. The PERSONAL group is about the human: identity, credentials,
| their own profile. The ACCOUNT-SCOPED group resolves an acting account from
| the X-Sendscape-Account header and is gated per ability, so the whole
| permission surface is readable here rather than scattered across controllers
| where a new endpoint can quietly forget its check.
*/
// verified.email on both groups: an unproven address reaches nothing past
// /auth/me until the emailed code is entered (EnsureEmailVerified).
// not.suspended: an operator-suspended account reaches nothing at all.
Route::middleware(['auth:sanctum', 'not.suspended', 'verified.email'])->group(function () {
    // One-time sign-in link for the MCP OAuth consent screen on the API host
    // (McpOAuthController). Personal, not per-account: the account is picked
    // on the consent screen itself.
    Route::post('/mcp/handoff', [McpConnectionController::class, 'handoff'])->middleware('throttle:10,1');

    Route::patch('/settings/profile', [SettingsController::class, 'updateProfile']);
    // Throttled: this is the one authenticated route that writes a globally
    // unique, publicly visible name, so it is the obvious target for anyone
    // scripting a land-grab on short handles.
    // current_password is validated here, so an unthrottled route is a password
    // oracle for anyone holding a stolen token. Same limiter as the account
    // delete, and for the same reason - not throttle:auth, which keys on an
    // `email` field this route doesn't send.
    Route::put('/settings/password', [SettingsController::class, 'updatePassword'])->middleware('throttle:6,1');
    // Same throttle as updatePassword and destroyAccount: these validate
    // current_password, which makes an unthrottled route a password oracle for
    // anyone holding a stolen token.
    Route::post('/settings/two-factor', [TwoFactorController::class, 'store'])->middleware('throttle:6,1');
    Route::post('/settings/two-factor/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:6,1');
    Route::post('/settings/two-factor/recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->middleware('throttle:6,1');
    Route::post('/settings/two-factor/recovery-codes/regenerate', [TwoFactorController::class, 'regenerateRecoveryCodes'])->middleware('throttle:6,1');
    Route::delete('/settings/two-factor', [TwoFactorController::class, 'destroy'])->middleware('throttle:6,1');

    Route::get('/settings/sessions', [SessionController::class, 'index']);
    Route::delete('/settings/sessions/{id}', [SessionController::class, 'destroy']);
    // Same limiter as the password change: this ends every other session.
    Route::post('/settings/sessions/revoke-others', [SessionController::class, 'revokeOthers'])
        ->middleware('throttle:6,1');
    Route::get('/settings/security-events', [SecurityEventController::class, 'index']);
    Route::get('/settings/timezones', [SettingsController::class, 'timezones']);
    Route::patch('/settings/preferences', [SettingsController::class, 'updatePreferences']);
    Route::get('/settings/countries', [SettingsController::class, 'countries']);
    Route::post('/settings/quota-timezone', [SettingsController::class, 'setQuotaTimezone']);
    Route::get('/settings/notifications', [SettingsController::class, 'notifications']);
    Route::patch('/settings/notifications', [SettingsController::class, 'updateNotifications']);
    Route::put('/settings/avatar', [SettingsController::class, 'updateAvatar'])->middleware('throttle:avatar');
    Route::delete('/settings/avatar', [SettingsController::class, 'destroyAvatar']);
    // Validating current_password makes this a password oracle, so it is
    // throttled. Not throttle:auth - that limiter keys on the request's `email`
    // field, which this route doesn't send, so every caller would share one
    // bucket. The default limiter keys per authenticated user, which is right.
    // Deliberately personal: a member calling this deletes their OWN account,
    // never the one they are a guest on.
    Route::delete('/settings/account', [SettingsController::class, 'destroyAccount'])->middleware('throttle:6,1');

    // Invitations addressed to ME, by id - the in-app banner path.
    Route::post('/invitations/{invitation}/accept', [TeamController::class, 'acceptById'])->middleware('throttle:6,1');
    Route::delete('/invitations/{invitation}', [TeamController::class, 'decline']);
    // By token - the emailed link.
    Route::post('/invitations/token/{token}/accept', [TeamController::class, 'acceptByToken'])->middleware('throttle:6,1');

});

// LIMITED MODE - the only account routes a SUSPENDED account still reaches:
// its health, restriction history, policy acceptances and appeals. Everything
// else stays behind not.suspended. suspended.self keeps a suspended person on
// their own account (never a team account via the header).
Route::middleware(['auth:sanctum', 'verified.email', 'account', 'suspended.self'])->group(function () {
    Route::middleware('ability:account.read')->group(function () {
        Route::get('/health', [HealthController::class, 'show']);
        Route::get('/health/restrictions', [HealthController::class, 'restrictions']);
        Route::get('/policy-acceptances', [HealthController::class, 'acceptances']);
        Route::get('/appeals', [AppealController::class, 'index']);
        Route::get('/appeals/eligibility', [AppealController::class, 'eligibility']);
        Route::get('/appeals/{appeal}', [AppealController::class, 'show'])->whereNumber('appeal');
    });
    Route::middleware(['ability:appeals.write', 'throttle:20,60'])->group(function () {
        Route::post('/appeals', [AppealController::class, 'store']);
        Route::post('/health/self-resume', [HealthController::class, 'selfResume']);
        Route::post('/appeals/{appeal}/messages', [AppealController::class, 'reply'])->whereNumber('appeal');
        Route::post('/appeals/{appeal}/withdraw', [AppealController::class, 'withdraw'])->whereNumber('appeal');
    });
});

Route::middleware(['auth:sanctum', 'not.suspended', 'verified.email', 'account'])->group(function () {
    Route::middleware('ability:account.read')->group(function () {
        // Announced policy changes not yet acknowledged (dashboard notice).
        Route::get('/policy-notices', [PolicyNoticeController::class, 'index']);
        Route::post('/policy-notices/acknowledge', [PolicyNoticeController::class, 'acknowledge'])
            ->middleware(['ability:policies.acknowledge', 'throttle:20,1']);
        Route::get('/overview', [OverviewController::class, 'index']);
        Route::get('/stats/sends', [StatsController::class, 'sends']);

        Route::get('/domains', [DomainController::class, 'index']);
        Route::get('/domains/regions', [DomainController::class, 'regions']);
        Route::get('/domains/{domain}', [DomainController::class, 'show']);
        Route::get('/domains/{domain}/domain-connect', [DomainController::class, 'domainConnect']);
        Route::get('/domains/{domain}/fast-lane', [FastLaneController::class, 'show']);
        Route::get('/domains/{domain}/bimi', [DomainBimiController::class, 'show']);
        Route::get('/domains/{domain}/inbound/stats', [DomainInboundController::class, 'stats']);

        // Transactional recipient addresses ARE the deliverability data a
        // viewer exists to watch, so this stays on account.read while the
        // broadcast recipient roster below does not. The tension is real and
        // deliberate.
        Route::get('/send-logs', [SendLogController::class, 'index']);
        // Before the {sendLog} route, or "export.csv" is captured as an id.
        Route::get('/send-logs/export.csv', [SendLogController::class, 'export']);
        Route::get('/send-logs/{sendLog}', [SendLogController::class, 'show']);
        Route::get('/send-logs/{sendLog}/insights', [SendLogController::class, 'insights']);

        // The custom sending limit.
        Route::get('/sending-controls', [SendingControlsController::class, 'show']);

        Route::get('/suppressions', [SuppressionController::class, 'index']);
        Route::get('/suppressions/export.csv', [SuppressionController::class, 'export']);

        // Hard bounces, one row per address (2026-12-05). Before any {param} route.
        Route::get('/bounces', [BounceController::class, 'index']);
        Route::get('/bounces/export.csv', [BounceController::class, 'export']);

        Route::get('/broadcasts', [BroadcastController::class, 'index']);
        Route::get('/broadcasts/audience-count', [BroadcastController::class, 'audienceCount']);
        Route::get('/broadcasts/{broadcast}', [BroadcastController::class, 'show']);

        Route::get('/automations', [AutomationController::class, 'index']);
        Route::get('/automations/{automation}', [AutomationController::class, 'show']);
        Route::get('/events', [EventController::class, 'index']);
    });

    // The custom sending limit changes how the whole account sends - the
    // same people who manage its keys.
    Route::middleware(['ability:keys.write', 'throttle:20,1'])->group(function () {
        Route::put('/sending-controls/custom-limit', [SendingControlsController::class, 'setCustomLimit']);
        Route::post('/sending-controls/custom-limit/enable', [SendingControlsController::class, 'enableCustomLimit']);
    });

    Route::middleware('ability:domains.write')->group(function () {
        Route::post('/domains', [DomainController::class, 'store']);
        Route::post('/domains/{domain}/verify', [DomainController::class, 'verify']);
        // Only the tracking toggles are editable (see DomainController::update).
        Route::patch('/domains/{domain}', [DomainController::class, 'update']);
        Route::delete('/domains/{domain}', [DomainController::class, 'destroy']);
        Route::post('/domains/{domain}/fast-lane', [FastLaneController::class, 'store'])->middleware('throttle:6,1');
        Route::delete('/domains/{domain}/fast-lane', [FastLaneController::class, 'destroy']);
        Route::patch('/domains/{domain}/bimi', [DomainBimiController::class, 'update']);
        Route::put('/domains/{domain}/bimi/logo', [DomainBimiController::class, 'updateLogo'])->middleware('throttle:avatar');
        Route::delete('/domains/{domain}/bimi/logo', [DomainBimiController::class, 'destroyLogo']);
        // Receiving, per domain (DomainInboundController).
        Route::patch('/domains/{domain}/inbound', [DomainInboundController::class, 'update']);
        Route::post('/domains/{domain}/inbound/check', [DomainInboundController::class, 'check']);
    });

    Route::middleware('ability:inbound.read')->group(function () {
        Route::get('/received-emails', [InboundEmailController::class, 'index']);
        Route::get('/received-emails/{inboundEmail}', [InboundEmailController::class, 'show']);
        Route::get('/received-emails/{inboundEmail}/attachments/{index}', [InboundEmailController::class, 'attachment'])->whereNumber('index');
    });

    // AI assistants (MCP). Not behind keys.*: the controller shows owners and
    // admins every connection and everyone else only their own.
    Route::get('/mcp-connections', [McpConnectionController::class, 'index']);
    Route::delete('/mcp-connections/{connection}', [McpConnectionController::class, 'destroy']);

    // A key sends as the account forever and survives its creator's removal,
    // so even the prefix list is owner/admin only.
    Route::middleware('ability:keys.read')->group(function () {
        Route::get('/api-keys', [ApiKeyController::class, 'index']);
        Route::get('/smtp-credentials', [SmtpCredentialController::class, 'index']);
    });

    Route::middleware('ability:keys.write')->group(function () {
        Route::post('/api-keys', [ApiKeyController::class, 'store']);
        Route::delete('/api-keys/{apiKey}', [ApiKeyController::class, 'destroy']);
        Route::post('/smtp-credentials', [SmtpCredentialController::class, 'store']);
        Route::delete('/smtp-credentials/{smtpCredential}', [SmtpCredentialController::class, 'destroy']);
    });

    Route::middleware('ability:webhooks.read')->group(function () {
        Route::get('/webhooks', [WebhookEndpointController::class, 'index']);
        Route::get('/webhooks/{endpoint}/deliveries', [WebhookEndpointController::class, 'deliveries']);
    });

    Route::middleware('ability:webhooks.write')->group(function () {
        Route::post('/webhooks', [WebhookEndpointController::class, 'store']);
        Route::patch('/webhooks/{endpoint}', [WebhookEndpointController::class, 'update']);
        Route::delete('/webhooks/{endpoint}', [WebhookEndpointController::class, 'destroy']);
        // A test is a synchronous outbound request - cap it.
        Route::post('/webhooks/{endpoint}/test', [WebhookEndpointController::class, 'test'])->middleware('throttle:6,1');
        Route::post('/webhooks/{endpoint}/rotate-secret', [WebhookEndpointController::class, 'rotateSecret']);
        Route::post('/webhooks/{endpoint}/deliveries/{delivery}/retry', [WebhookEndpointController::class, 'retry']);
    });

    Route::middleware('ability:suppressions.write')->group(function () {
        Route::post('/suppressions', [SuppressionController::class, 'store']);
        Route::post('/suppressions/import', [SuppressionController::class, 'import']);
        Route::delete('/suppressions/{suppression}', [SuppressionController::class, 'destroy']);
    });

    Route::middleware('ability:contacts.read')->group(function () {
        Route::get('/contacts', [ContactController::class, 'index']);
        Route::get('/contacts/property-keys', [ContactController::class, 'propertyKeys']);
        Route::get('/contact-groups', [ContactGroupController::class, 'index']);
        Route::get('/segments', [SegmentController::class, 'index']);
        // A POST because rules are a nested object; it writes nothing.
        Route::post('/segments/count', [SegmentController::class, 'count']);
        // Lists contact addresses - precisely what a viewer must not see.
        Route::get('/broadcasts/{broadcast}/recipients', [BroadcastController::class, 'recipients']);
        // Runs and the event log name contacts, so they sit with them.
        Route::get('/automations/{automation}/runs', [AutomationController::class, 'runs']);
        Route::get('/automation-runs/{run}', [AutomationRunController::class, 'show']);
        Route::get('/events/log', [EventController::class, 'log']);
    });

    Route::middleware('ability:contacts.write')->group(function () {
        Route::post('/contacts', [ContactController::class, 'store']);
        Route::post('/contacts/import', [ContactController::class, 'import']);
        Route::patch('/contacts/{contact}', [ContactController::class, 'update']);
        Route::delete('/contacts/{contact}', [ContactController::class, 'destroy']);

        Route::post('/contact-groups', [ContactGroupController::class, 'store']);
        Route::patch('/contact-groups/{contactGroup}', [ContactGroupController::class, 'update']);
        Route::delete('/contact-groups/{contactGroup}', [ContactGroupController::class, 'destroy']);

        Route::post('/segments', [SegmentController::class, 'store']);
        Route::patch('/segments/{segment}', [SegmentController::class, 'update']);
        Route::delete('/segments/{segment}', [SegmentController::class, 'destroy']);
    });

    Route::middleware('ability:broadcasts.write')->group(function () {
        Route::post('/broadcasts', [BroadcastController::class, 'store']);
        Route::patch('/broadcasts/{broadcast}', [BroadcastController::class, 'update']);
        Route::delete('/broadcasts/{broadcast}', [BroadcastController::class, 'destroy']);
        Route::post('/broadcasts/{broadcast}/send', [BroadcastController::class, 'send']);
        // Preview needs a contact's values, so it is a write-side ability like
        // the recipient list; the test is a real send through the domain.
        Route::get('/broadcasts/{broadcast}/preview', [BroadcastController::class, 'preview']);
        Route::post('/broadcasts/{broadcast}/test', [BroadcastController::class, 'test'])->middleware('throttle:broadcast-test');
        Route::post('/broadcasts/{broadcast}/cancel', [BroadcastController::class, 'cancel']);
        // Staged sending paused it: send the rest, or give up on it.
        Route::post('/broadcasts/{broadcast}/resume', [BroadcastController::class, 'resume']);
        Route::post('/broadcasts/{broadcast}/stop', [BroadcastController::class, 'stop']);
    });

    Route::middleware('ability:automations.write')->group(function () {
        Route::post('/automations', [AutomationController::class, 'store']);
        Route::post('/automations/ai-draft', [AutomationController::class, 'aiDraft'])->middleware(['verified.email', 'throttle:automation-ai']);
        Route::patch('/automations/{automation}', [AutomationController::class, 'update']);
        Route::delete('/automations/{automation}', [AutomationController::class, 'destroy']);
        Route::post('/automations/{automation}/enable', [AutomationController::class, 'enable']);
        Route::post('/automations/{automation}/stop', [AutomationController::class, 'stop']);
        // A test run is a real send to that contact, hence the same limiter as a broadcast test.
        Route::post('/automations/{automation}/test', [AutomationController::class, 'test'])->middleware('throttle:broadcast-test');
        Route::post('/automation-runs/{run}/cancel', [AutomationRunController::class, 'cancel']);

        Route::post('/events', [EventController::class, 'store']);
        Route::post('/events/send', [EventController::class, 'send'])->middleware('throttle:broadcast-test');
        Route::patch('/events/{event}', [EventController::class, 'update']);
        Route::delete('/events/{event}', [EventController::class, 'destroy']);
    });

    Route::middleware('ability:team.read')->group(function () {
        Route::get('/team', [TeamController::class, 'index']);
        // Deliberately NOT team.manage: leaving an account is always allowed,
        // and removing somebody else is refused by the controller, which
        // checks team.manage itself. A route gate here would block a viewer
        // from resigning their own seat.
        Route::delete('/team/members/{membership}', [TeamController::class, 'removeMember']);
    });

    Route::middleware('ability:team.manage')->group(function () {
        Route::post('/team/invitations', [TeamController::class, 'invite'])->middleware('throttle:invite');
        Route::post('/team/invitations/{invitation}/resend', [TeamController::class, 'resend'])->middleware('throttle:invite');
        Route::delete('/team/invitations/{invitation}', [TeamController::class, 'revokeInvitation']);
        Route::patch('/team/members/{membership}', [TeamController::class, 'updateMember']);
    });

});

/*
|--------------------------------------------------------------------------
| Superadmin API (platform operators only; flag granted via user:promote)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'superadmin'])->prefix('superadmin')->group(function () {
    Route::get('/stats', [SuperadminStatsController::class, 'index']);
    // Read-only operator tokens for the local admin MCP (tools/admin-mcp).
    Route::get('/api-tokens', [\App\Http\Controllers\Superadmin\ApiTokenController::class, 'index']);
    Route::post('/api-tokens', [\App\Http\Controllers\Superadmin\ApiTokenController::class, 'store'])->middleware('throttle:10,1');
    Route::delete('/api-tokens/{token}', [\App\Http\Controllers\Superadmin\ApiTokenController::class, 'destroy']);
    // Trust & Safety: appeal queue, review bundle and decisions.
    Route::get('/appeals', [SuperadminAppealController::class, 'index']);
    Route::get('/appeals/pending-count', [SuperadminAppealController::class, 'pendingCount']);
    Route::get('/appeals/{appeal}', [SuperadminAppealController::class, 'show'])->whereNumber('appeal');
    Route::post('/appeals/{appeal}/request-info', [SuperadminAppealController::class, 'requestInfo'])->whereNumber('appeal');
    Route::post('/appeals/{appeal}/approve', [SuperadminAppealController::class, 'approve'])->whereNumber('appeal');
    Route::post('/appeals/{appeal}/reject', [SuperadminAppealController::class, 'reject'])->whereNumber('appeal');
    // Policies in force, acceptance counts, and the policy-update email.
    Route::get('/policies', [SuperadminPolicyController::class, 'index']);
    Route::post('/policies/announce', [SuperadminPolicyController::class, 'announce'])->middleware('throttle:6,60');
    Route::get('/delivery-health', [SuperadminDeliveryHealthController::class, 'index']);
    // Per-region cost + SES send rate / 24h quota that every send is paced to.
    Route::get('/regions', [RegionController::class, 'index']);
    Route::patch('/regions/{region}', [RegionController::class, 'update']);
    Route::get('/regions/{region}/domains', [RegionController::class, 'domains']);
    Route::post('/regions/{region}/move-domains', [RegionController::class, 'moveDomains'])->middleware('throttle:10,1');
    Route::get('/regions/{region}/move-domains', [RegionController::class, 'moveProgress']);
    // The AWS accounts we send through + their live standing per region.
    Route::get('/ses-accounts', [SesAccountController::class, 'index']);
    Route::post('/ses-accounts', [SesAccountController::class, 'store'])->middleware('throttle:10,1');
    Route::patch('/ses-accounts/{sesAccount}', [SesAccountController::class, 'update']);
    Route::post('/ses-accounts/{sesAccount}/check', [SesAccountController::class, 'check'])->middleware('throttle:10,1');
    Route::delete('/ses-accounts/{sesAccount}', [SesAccountController::class, 'destroy']);
    // Platform-wide Email Metrics (the customer Overview's maths), + its filter pickers.
    Route::get('/email-metrics', [SuperadminEmailMetricsController::class, 'index']);
    Route::get('/email-metrics/users', [SuperadminEmailMetricsController::class, 'users']);
    Route::get('/email-metrics/domains', [SuperadminEmailMetricsController::class, 'domains']);
    Route::get('/users', [SuperadminUserController::class, 'index']);
    Route::get('/users/{user}', [SuperadminUserController::class, 'show']);
    Route::get('/users/{user}/logins', [SuperadminUserController::class, 'logins']);
    Route::get('/users/{user}/restrictions', [SuperadminUserRestrictionController::class, 'index']);
    Route::get('/users/{user}/health', [SuperadminUserRestrictionController::class, 'health']);
    Route::patch('/users/{user}', [SuperadminUserController::class, 'update']);
    Route::post('/users/{user}/pause', [SuperadminUserController::class, 'pause']);
    Route::post('/users/{user}/unpause', [SuperadminUserController::class, 'unpause']);
    Route::post('/users/{user}/close-review', [SuperadminUserController::class, 'closeReview']);
    Route::post('/users/{user}/message', [SuperadminUserController::class, 'sendMessage']);
    Route::post('/users/{user}/verify-email', [SuperadminUserController::class, 'verifyEmail']);
    // Full account lockout - distinct from pause, which only stops sending.
    Route::post('/users/{user}/suspend', [SuperadminUserController::class, 'suspend']);
    Route::post('/users/{user}/unsuspend', [SuperadminUserController::class, 'unsuspend']);
    Route::post('/users/{user}/approve', [SuperadminUserController::class, 'approve']);
    Route::put('/users/{user}/password', [SuperadminUserController::class, 'setPassword']);
    Route::post('/users/{user}/password-reset', [SuperadminUserController::class, 'sendPasswordReset']);
    // Optional permanent email ban, written before the purge scrubs the address.
    Route::delete('/users/{user}', [SuperadminUserController::class, 'destroy']);

    // One customer's domains, through the same DomainManager the customer uses.
    // scopeBindings: a {domain} belonging to anyone else is a 404.
    Route::scopeBindings()->group(function () {
        Route::get('/users/{user}/domains', [SuperadminUserDomainController::class, 'index']);
        Route::post('/users/{user}/domains', [SuperadminUserDomainController::class, 'store']);
        Route::patch('/users/{user}/domains/{domain}', [SuperadminUserDomainController::class, 'update']);
        Route::post('/users/{user}/domains/{domain}/verify', [SuperadminUserDomainController::class, 'verify']);
        Route::post('/users/{user}/domains/{domain}/transfer', [SuperadminUserDomainController::class, 'transfer']);
        Route::post('/users/{user}/domains/{domain}/move-region', [SuperadminUserDomainController::class, 'moveRegion']);
        Route::delete('/users/{user}/domains/{domain}', [SuperadminUserDomainController::class, 'destroy']);
        // Re-enable a domain DomainHealth disabled on its own rates.
        Route::post('/users/{user}/domains/{domain}/enable', [SuperadminUserDomainController::class, 'enable']);
        Route::post('/users/{user}/domains/{domain}/fast-lane', [SuperadminUserDomainController::class, 'fastLane']);
    });

    Route::get('/bans', [SuperadminBanController::class, 'index']);
    Route::post('/bans', [SuperadminBanController::class, 'store']);
    Route::delete('/bans/{ban}', [SuperadminBanController::class, 'destroy']);
    Route::get('/suppressions', [SuperadminSuppressionController::class, 'index']);
    Route::delete('/suppressions/{suppression}', [SuperadminSuppressionController::class, 'destroy']);
    // Domain blocklist: blocks the domain + every subdomain for signup and sending.
    Route::get('/fast-lane-requests', [FastLaneRequestController::class, 'index']);
    Route::post('/fast-lane-requests/{fastLaneRequest}/approve', [FastLaneRequestController::class, 'approve']);
    Route::post('/fast-lane-requests/{fastLaneRequest}/reject', [FastLaneRequestController::class, 'reject']);
    Route::get('/send-streams', [SuperadminSendStreamController::class, 'index']);
    Route::post('/send-streams/{stream}/release', [SuperadminSendStreamController::class, 'release']);
    Route::post('/send-streams/{stream}/cancel', [SuperadminSendStreamController::class, 'cancel']);
    Route::get('/blocked-domains', [SuperadminBlockedDomainController::class, 'index']);
    Route::post('/blocked-domains', [SuperadminBlockedDomainController::class, 'store']);
    Route::delete('/blocked-domains/{blockedDomain}', [SuperadminBlockedDomainController::class, 'destroy']);
    Route::get('/blocked-domains/{blockedDomain}/matches', [SuperadminBlockedDomainController::class, 'matches']);
    Route::post('/blocked-domains/{blockedDomain}/suspend-matches', [SuperadminBlockedDomainController::class, 'suspendMatches']);
    Route::get('/disposable-domains', [SuperadminDisposableDomainController::class, 'show']);
    Route::post('/disposable-domains/refresh', [SuperadminDisposableDomainController::class, 'refresh'])->middleware('throttle:6,1');
    Route::get('/disposable-domains/check', [SuperadminDisposableDomainController::class, 'check']);
    Route::post('/disposable-domains/allow', [SuperadminDisposableDomainController::class, 'allow']);
    Route::delete('/disposable-domains/allow/{domain}', [SuperadminDisposableDomainController::class, 'disallow']);
    Route::get('/send-logs', [SuperadminSendLogController::class, 'index']);
    // Every customer's broadcasts with send duration, + per-user/per-domain totals.
    Route::get('/broadcasts', [SuperadminBroadcastController::class, 'index']);
    Route::get('/broadcasts/summary', [SuperadminBroadcastController::class, 'summary']);
    // Domain cleanup periods (unverified removal, suspended release).
    Route::get('/domain-cleanup', [DomainCleanupController::class, 'show']);
    Route::patch('/domain-cleanup', [DomainCleanupController::class, 'update']);
    // Product announcements from Sendscape to its own opted-in users. Sends
    // fan out on the queue; each one still passes through PlatformMailer.
    Route::get('/announcements', [SuperadminAnnouncementController::class, 'index']);
    Route::post('/announcements', [SuperadminAnnouncementController::class, 'store']);
    Route::get('/announcements/audience', [SuperadminAnnouncementController::class, 'audience']);
    Route::get('/announcements/{announcement}', [SuperadminAnnouncementController::class, 'show']);
    Route::patch('/announcements/{announcement}', [SuperadminAnnouncementController::class, 'update']);
    Route::delete('/announcements/{announcement}', [SuperadminAnnouncementController::class, 'destroy']);
    Route::post('/announcements/{announcement}/test', [SuperadminAnnouncementController::class, 'testSend']);
    Route::post('/announcements/{announcement}/send', [SuperadminAnnouncementController::class, 'send']);
    // Sendscape's own emails (verification, receipts, alerts...): editable
    // copy over shipped defaults, plus the brand chrome around all of them.
    Route::get('/email-templates', [SuperadminEmailTemplateController::class, 'index']);
    Route::get('/email-branding', [SuperadminEmailTemplateController::class, 'branding']);
    Route::patch('/email-branding', [SuperadminEmailTemplateController::class, 'updateBranding']);
    Route::get('/email-templates/{key}', [SuperadminEmailTemplateController::class, 'show']);
    Route::patch('/email-templates/{key}', [SuperadminEmailTemplateController::class, 'update']);
    Route::delete('/email-templates/{key}', [SuperadminEmailTemplateController::class, 'destroy']);
    Route::post('/email-templates/{key}/preview', [SuperadminEmailTemplateController::class, 'preview'])->middleware('throttle:120,1');
    Route::post('/email-templates/{key}/test', [SuperadminEmailTemplateController::class, 'test'])->middleware('throttle:6,1');

    Route::get('/integrations', [SuperadminIntegrationController::class, 'index']);
    Route::patch('/integrations/{integration}', [SuperadminIntegrationController::class, 'update']);
});

/*
|--------------------------------------------------------------------------
| Webhooks (no auth middleware; verified internally)
|--------------------------------------------------------------------------
*/
Route::post('/webhooks/sns', [SnsController::class, 'handle'])->middleware('throttle:sns');

/*
|--------------------------------------------------------------------------
| Internal API for the Node SMTP daemon (shared-secret auth)
|--------------------------------------------------------------------------
*/
Route::middleware('smtp.daemon')->prefix('internal/smtp')->group(function () {
    Route::post('/auth', [SmtpRelayController::class, 'authenticate']);
    Route::post('/relay', [SmtpRelayController::class, 'relay']);
});
