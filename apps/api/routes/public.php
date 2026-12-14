<?php

use App\Http\Controllers\Api\AccountApiController;
use App\Http\Controllers\Api\AutomationApiController;
use App\Http\Controllers\Api\EmailBatchController;
use App\Http\Controllers\Api\EmailController;
use App\Http\Controllers\Api\ReceivedEmailController;
use App\Http\Controllers\PublicImageController;
use App\Http\Controllers\UploadPageController;
use Illuminate\Support\Facades\Route;

// Permanent images hosted for email bodies (MCP create_upload / upload_from_url
// with kind=image). Unguessable 40-char key; raster types only, never SVG.
Route::get('/i/{key}.{ext}', [PublicImageController::class, 'show'])
    ->where(['key' => '[A-Za-z0-9]{40}', 'ext' => 'png|jpg|gif|webp']);

// The in-chat upload box (MCP show_upload_box) posts the file here from the AI
// host's sandboxed iframe. Token-as-capability like /upload/{token} in web.php;
// JSON and no CSRF because it is cross-origin. CORS: config/cors.php.
Route::post('/upload/{token}/direct', [UploadPageController::class, 'direct'])
    ->where('token', '[A-Za-z0-9]{48}')
    ->middleware('throttle:30,1');

/*
|--------------------------------------------------------------------------
| Public customer API (no /api prefix) - e.g. https://api.sendscape.ai/v1/emails
|--------------------------------------------------------------------------
| Registered without the /api prefix so the customer-facing endpoints read
| cleanly (Resend-style). Authenticated by API key.
*/
// throttle:send is a flood cap, not a send cap: the daily/monthly quota is the
// customer's real limit. It exists because every rejected send writes a
// send_logs row, so an exhausted key hammering the endpoint at line speed
// would otherwise write unbounded rows at zero quota cost. Route-level
// middleware runs AFTER api.key, so every bucket is keyed per key owner and
// idempotency never claims a key for an unauthenticated request.
Route::middleware('api.key')->prefix('v1')->group(function () {
    Route::post('/emails', [EmailController::class, 'store'])->middleware(['throttle:send', 'idempotency']);
    Route::post('/emails/batch', [EmailBatchController::class, 'store'])->middleware(['throttle:send-batch', 'idempotency']);

    // Events trigger automations. A sending-only key may send them (an event
    // is how an app causes mail), but only a full-access key manages them.
    // Never a domain-bound key: the automation an event starts carries its
    // own From, which may be any of the account's domains (same rule as MCP).
    Route::post('/events/send', [AutomationApiController::class, 'sendEvent'])->middleware(['api.scope:unbound', 'throttle:send', 'idempotency']);

    Route::middleware(['api.scope:full,unbound', 'throttle:emails-read'])->group(function () {
        Route::get('/events', [AutomationApiController::class, 'listEvents']);
        Route::post('/events', [AutomationApiController::class, 'createEvent']);

        Route::get('/automations', [AutomationApiController::class, 'index']);
        Route::post('/automations', [AutomationApiController::class, 'store']);
        Route::get('/automations/{id}', [AutomationApiController::class, 'show'])->whereNumber('id');
        Route::patch('/automations/{id}', [AutomationApiController::class, 'update'])->whereNumber('id');
        Route::delete('/automations/{id}', [AutomationApiController::class, 'destroy'])->whereNumber('id');
        Route::post('/automations/{id}/stop', [AutomationApiController::class, 'stop'])->whereNumber('id');
        Route::get('/automations/{id}/runs', [AutomationApiController::class, 'runs'])->whereNumber('id');
        Route::get('/automations/{id}/runs/{runId}', [AutomationApiController::class, 'run'])->whereNumber(['id', 'runId']);
        Route::post('/automations/{id}/runs/{runId}/cancel', [AutomationApiController::class, 'cancelRun'])->whereNumber(['id', 'runId']);
    });

    // Reads need a full-access key - a leaked sending-only key must not read the log.
    Route::middleware(['api.scope:full', 'throttle:emails-read'])->group(function () {
        // Quotas and limits in one call (Resend's usage API).
        Route::get('/usage', [AccountApiController::class, 'usage']);

        // The account's own monthly sending cap (Mailgun's custom limit). It
        // is account-wide, so a domain-bound key cannot touch it, and a key
        // may only tighten it (see AccountApiController::setCustomLimit).
        Route::get('/account/limit/custom', [AccountApiController::class, 'showCustomLimit']);
        Route::middleware('api.scope:unbound')->group(function () {
            Route::put('/account/limit/custom', [AccountApiController::class, 'setCustomLimit']);
            Route::put('/account/limit/custom/enable', [AccountApiController::class, 'enableCustomLimit']);
        });

        Route::get('/emails', [EmailController::class, 'index']);
        Route::get('/emails/{id}', [EmailController::class, 'show'])->whereNumber('id');

        // Received mail (inbound), Resend's path.
        Route::get('/emails/receiving', [ReceivedEmailController::class, 'index']);
        Route::get('/emails/receiving/{id}', [ReceivedEmailController::class, 'show'])->whereNumber('id');
        Route::get('/emails/receiving/{id}/attachments/{index}', [ReceivedEmailController::class, 'attachment'])
            ->whereNumber('id')->whereNumber('index');
    });
});
