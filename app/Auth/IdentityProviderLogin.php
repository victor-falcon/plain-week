<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Fortify;

/**
 * What a login through an identity provider (single sign-on, Google, Apple) shares once the provider said who the
 * user is: signing in, through Fortify's two-factor challenge when the account has it on, and a re-authentication
 * (instead of typing a password): marking the password confirmed and where it returns.
 */
final class IdentityProviderLogin
{
    /**
     * Signs the user in, through Fortify's two-factor challenge when the account has two-factor on: the provider
     * proves who the user is, the account's own second factor still applies here.
     */
    public static function complete(Request $request, User $user): RedirectResponse
    {
        if ($user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null) {
            $request->session()->put([
                'login.id' => $user->getKey(),
                'login.remember' => true,
            ]);

            TwoFactorAuthenticationChallenged::dispatch($user);

            return redirect()->route('two-factor.login');
        }

        Auth::login($user, remember: true);
        $request->session()->regenerate();

        return redirect()->intended(Fortify::redirects('login'));
    }

    /**
     * The provider re-authenticated the signed-in account: it counts as confirming the password. Back to where
     * `confirmTarget()` stored.
     */
    public static function confirmed(Request $request): RedirectResponse
    {
        $request->session()->passwordConfirmed();

        return redirect()->intended(route('profile.edit'));
    }

    /**
     * Where a re-authentication returns: the page RequirePassword sent to the confirm page, or else the page with the
     * button (e.g. "Delete account"). Only a URL of this app, never another site the Referer may name.
     */
    public static function confirmTarget(Request $request): string
    {
        $previous = $request->headers->get('referer') ?? $request->session()->previousUrl();
        $target = $previous !== null && self::isConfirmPage($previous)
            ? $request->session()->get('url.intended')
            : $previous;

        return is_string($target) && self::isOwnUrl($target) && ! self::isConfirmPage($target)
            ? $target
            : route('profile.edit');
    }

    private static function isOwnUrl(string $url): bool
    {
        $root = rtrim(url('/'), '/');

        return $url === $root || str_starts_with($url, $root.'/');
    }

    private static function isConfirmPage(string $url): bool
    {
        return strtok($url, '?#') === route('password.confirm');
    }
}
