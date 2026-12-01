<?php

use App\Http\Controllers\Api\AppStorePurchaseController;
use App\Http\Controllers\Api\GooglePlayPurchaseController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\NativeSignInController;
use App\Http\Controllers\SyncController;
use App\Http\Middleware\AddResourceMetadataHeader;
use App\Http\Middleware\EnsureSaasEnabled;
use App\Http\Middleware\RememberTimezone;
use App\Http\Middleware\TouchAccessToken;
use Illuminate\Support\Facades\Route;

// Native sign-in (docs/architecture.md#native-sign-in): the app trades an Apple or Google ID token for the tokens
// /oauth/token would give. No auth (this is how the app gets a token); throttled per IP.
Route::prefix('v1/auth')->name('api.auth.')->group(function () {
    Route::get('providers', [NativeSignInController::class, 'providers'])->middleware('throttle:60,1')->name('providers');
    Route::post('native', [NativeSignInController::class, 'store'])->middleware('throttle:native-sign-in')->name('native');
});

// The app API for native apps and other token clients (docs/architecture.md#app-api), under /api. No session, cookies
// or CSRF: a Passport Bearer token (the `api` guard), either an OAuth access token (authorization code + PKCE) or a
// personal access token created in Settings › Agents & apps. Independent of MCP_ENABLED.
Route::prefix('v1')
    ->name('api.')
    ->middleware([AddResourceMetadataHeader::class, 'auth:api', TouchAccessToken::class])
    ->group(function () {
        // Works without a plan, so an app can show the paywall before syncing.
        Route::get('me', [MeController::class, 'show'])->middleware('throttle:api')->name('me');

        // Deletes the account like Settings › Profile (App Store guideline 5.1.1(v)); OAuth app tokens only.
        Route::delete('me', [MeController::class, 'destroy'])->middleware('throttle:api')->name('me.destroy');

        // The Android app reports a Google Play purchase (docs/saas.md#google-play); works without a plan, since it is
        // how one is bought. Only in SaaS mode: a self-hosted instance has nothing to buy.
        Route::post('billing/google-play', [GooglePlayPurchaseController::class, 'store'])
            ->middleware([EnsureSaasEnabled::class, 'throttle:api'])
            ->name('billing.google-play');

        // The iOS app reports its App Store transactions (docs/saas.md#app-store), verified offline; same rules.
        Route::post('billing/app-store', [AppStorePurchaseController::class, 'store'])
            ->middleware([EnsureSaasEnabled::class, 'throttle:api'])
            ->name('billing.app-store');

        // Exactly the web sync contract (routes/web.php): same controller, validation, LWW, cursor, X-Sync-Format
        // and X-Timezone. No EnsureHasAccess: in SaaS mode a planless account syncs here as a free account, with a
        // weekly limit on new tasks (App\Billing\FreeTier); the web sync stays paid-only.
        Route::middleware(['throttle:sync', RememberTimezone::class])
            ->prefix('sync')
            ->name('sync.')
            ->group(function () {
                Route::post('push', [SyncController::class, 'push'])->name('push');
                Route::get('pull', [SyncController::class, 'pull'])->name('pull');
            });
    });
