<?php

use App\Http\Controllers\Auth\SocialLoginController;
use App\Http\Controllers\Billing\AppStoreWebhookController;
use App\Http\Controllers\Billing\GooglePlayNotificationController;
use App\Http\Controllers\Billing\WebhookController;
use App\Http\Controllers\CalendarFeedController;
use App\Http\Controllers\RobotsController;
use App\Http\Middleware\AddResourceMetadataHeader;
use App\Http\Middleware\AddRobotsTag;
use App\Http\Middleware\EnsureSaasEnabled;
use App\Http\Middleware\EnsureSocialLoginEnabled;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetLocale;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\ConstraintViolation;
use Lcobucci\JWT\Validation\RequiredConstraintsViolated;
use League\OAuth2\Server\Exception\OAuthServerException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Outside the web group: crawlers get no session or cookies. Dynamic so APP_NOINDEX can close the instance.
        then: function () {
            Route::get('robots.txt', RobotsController::class)->name('robots');

            // The ICS subscription feed, outside the web group: calendar apps send no cookies, the token is the
            // credential. See docs/architecture.md, "ICS feed".
            Route::get('calendar/{token}.ics', CalendarFeedController::class)
                ->where('token', '[A-Za-z0-9_-]{43}')
                ->middleware('throttle:ics-feed')
                ->name('ics-feed.show');

            // Cashier's path, outside the web group (no session, no CSRF); the signature is checked instead.
            Route::post('stripe/webhook', [WebhookController::class, 'handleWebhook'])
                ->middleware(EnsureSaasEnabled::class)
                ->name('cashier.webhook');

            // Google Play real-time developer notifications from a Pub/Sub push subscription, outside the web group;
            // the shared token in the URL is the credential.
            Route::post('google-play/rtdn', GooglePlayNotificationController::class)
                ->middleware(EnsureSaasEnabled::class)
                ->name('google-play.rtdn');

            // Sign in with Apple posts its answer here from appleid.apple.com (`form_post`). Outside the web group:
            // the session cookie (SameSite=Lax) isn't sent on that cross-site POST, so a session would only replace
            // it and CSRF can't apply. The handler hands the fields on to the GET callback. See SocialLoginController.
            Route::post('auth/apple/callback', [SocialLoginController::class, 'handoff'])
                ->defaults('provider', 'apple')
                ->middleware([EnsureSocialLoginEnabled::class, 'throttle:social-login-callback'])
                ->name('social.apple.handoff');

            // App Store Server Notifications v2, outside the web group too; the signed payload is the credential.
            Route::post('webhooks/app-store', AppStoreWebhookController::class)
                ->middleware([EnsureSaasEnabled::class, 'throttle:120,1'])
                ->name('app-store.webhook');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(AddRobotsTag::class);

        // It wraps `auth:api` to add the WWW-Authenticate header to its 401, so it must run before it.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: AddResourceMetadataHeader::class);

        $middleware->encryptCookies(except: ['appearance']);

        // Sync payloads (web and app API) must round-trip byte for byte (empty notes, leading spaces).
        $isSync = fn (Request $request) => $request->is('sync/*', 'api/*/sync/*');
        $middleware->trimStrings(except: [$isSync]);
        $middleware->convertEmptyStringsToNull(except: [$isSync]);

        $middleware->web(append: [
            SetLocale::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Passport's token guard reports every bearer token it rejects (expired, revoked, missing) before answering
        // 401. Agents and apps refresh on that 401, so it is routine traffic, not an error. A token whose signature
        // doesn't verify is still reported: when every token fails that way, the key pair changed (a restore without
        // `storage/oauth-*.key`). Other OAuth errors stay reported too.
        $exceptions->dontReportWhen(function (Throwable $e): bool {
            if (! $e instanceof OAuthServerException || $e->getErrorType() !== 'access_denied') {
                return false;
            }

            $violations = $e->getPrevious() instanceof RequiredConstraintsViolated ? $e->getPrevious()->violations() : [];

            return ! collect($violations)->contains(fn (ConstraintViolation $violation) => $violation->constraint === SignedWith::class);
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*', 'sync/*', 'stripe/*', 'google-play/*', 'webhooks/*', 'mcp', 'oauth/token', 'oauth/register') || $request->expectsJson(),
        );
    })->create();
