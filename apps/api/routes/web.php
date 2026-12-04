<?php

use App\Http\Controllers\McpOAuthController;
use App\Http\Controllers\UploadPageController;
use App\Support\Brand;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json([
    'name' => Brand::name().' API',
    'docs' => Brand::siteUrl().'/docs',
]));

// Browser half of the MCP OAuth flow (claude.ai, ChatGPT, Cursor connectors).
// Passport's /oauth/authorize redirects a signed-out person to the route
// named `login`; sign-in happens in the SPA and hands back via a one-time
// link. See McpOAuthController. (web.php already runs in the web group.)
Route::prefix('oauth')->group(function () {
    Route::get('login', [McpOAuthController::class, 'login'])->name('login');
    Route::get('handoff/{code}', [McpOAuthController::class, 'handoff'])
        ->where('code', '[A-Za-z0-9]{48}')
        ->middleware('throttle:20,1')
        ->name('mcp.oauth.handoff');
    Route::post('approve', [McpOAuthController::class, 'approve'])
        ->middleware(['auth:web', 'throttle:20,1'])
        ->name('mcp.oauth.approve');
    Route::view('done', 'oauth.done')->name('mcp.oauth.done');
});

// Browser upload page for MCP create_upload: AI chats cannot pass file bytes
// to a tool, so the assistant hands the person this link. The token is the
// capability (single use, one hour). See UploadPageController.
Route::middleware('throttle:30,1')->group(function () {
    Route::get('upload/{token}', [UploadPageController::class, 'show'])->where('token', '[A-Za-z0-9]{48}');
    Route::post('upload/{token}', [UploadPageController::class, 'store'])->where('token', '[A-Za-z0-9]{48}');
});
