<?php

namespace App\Http\Middleware;

use App\Auth\Native\NativeProvider;
use App\Auth\Social\SocialLogin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The web sign-in routes of a provider (`/auth/google/*`, `/auth/apple/*`) are `404` unless it is configured
 * (config/social_login.php) and the instance is not `OIDC_ONLY`. Apple's `form_post` route names no provider
 * parameter: it is Apple's.
 */
class EnsureSocialLoginEnabled
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $provider = NativeProvider::tryFrom((string) ($request->route('provider') ?? NativeProvider::Apple->value));

        abort_unless($provider !== null && SocialLogin::enabled($provider), 404);

        return $next($request);
    }
}
