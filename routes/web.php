<?php

use App\Http\Controllers\Auth\OidcController;
use App\Http\Controllers\Auth\SocialLoginController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\SyncController;
use App\Http\Middleware\EnsureOidcEnabled;
use App\Http\Middleware\EnsureSocialLoginEnabled;
use App\Http\Middleware\EnsureWebPushConfigured;
use App\Http\Middleware\RememberTimezone;
use Illuminate\Support\Facades\Route;

// The planner is public: guests use it locally, signed-in users also sync. Email verification never gates it, and
// neither does a plan: in SaaS mode an account without one syncs as a free account (App\Billing\FreeTier).
Route::inertia('/', 'planner')->name('home');

// The app API has the same routes for Bearer tokens (routes/api.php). `throttle:sync` is per user. A free account's
// push is limited by SyncController, not refused.
Route::middleware(['auth', 'throttle:sync', RememberTimezone::class])->prefix('sync')->name('sync.')->group(function () {
    Route::post('push', [SyncController::class, 'push'])->name('push');
    Route::get('pull', [SyncController::class, 'pull'])->name('pull');
});

// This browser's Web Push subscription (see Settings › Notifications). Only when the instance has VAPID keys.
// Every account may subscribe, free ones included in SaaS mode.
Route::middleware(['auth', EnsureWebPushConfigured::class, RememberTimezone::class])
    ->prefix('notifications/subscriptions')
    ->name('notifications.subscriptions.')
    ->group(function () {
        Route::post('/', [PushSubscriptionController::class, 'store'])
            ->middleware('throttle:30,1')
            ->name('store');
        Route::delete('/', [PushSubscriptionController::class, 'destroy'])->name('destroy');
    });

// Logging in through an OpenID Connect IdP (config/oidc.php), and re-authenticating there instead of typing a
// password (`?confirm=1`). 404 while it is not configured or OIDC_ENABLED is off.
Route::middleware([EnsureOidcEnabled::class, 'throttle:oidc'])->prefix('auth/oidc')->name('oidc.')->group(function () {
    Route::get('redirect', [OidcController::class, 'redirect'])->name('redirect');
    Route::get('callback', [OidcController::class, 'callback'])->name('callback');
});

// "Continue with Google" and "Continue with Apple" (config/social_login.php), and re-authenticating there instead of
// typing a password (`?confirm=1`). 404 while the provider is not configured. Apple posts its answer to the same
// callback URL: that POST is outside the web group (bootstrap/app.php).
// Only starting a sign-in has the tight limit; its callbacks have a looser one, so a sign-in isn't cut off midway.
Route::middleware(EnsureSocialLoginEnabled::class)
    ->prefix('auth/{provider}')
    ->whereIn('provider', ['google', 'apple'])
    ->name('social.')
    ->group(function () {
        Route::get('redirect', [SocialLoginController::class, 'redirect'])->middleware('throttle:social-login')->name('redirect');
        Route::get('callback', [SocialLoginController::class, 'callback'])->middleware('throttle:social-login-callback')->name('callback');
    });

require __DIR__.'/settings.php';
require __DIR__.'/billing.php';
