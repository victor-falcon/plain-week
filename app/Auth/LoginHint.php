<?php

namespace App\Auth;

use Illuminate\Http\Request;

/**
 * The email an OAuth client suggests with `/oauth/authorize?...&login_hint=<email>` (OIDC Core 3.1.2.1), read from the
 * authorize URL a guest is sent back to after logging in or signing up, so the app's "or with your email" field lands
 * on a filled-in form. Only a valid email; anything else is ignored.
 */
final class LoginHint
{
    public static function email(Request $request): ?string
    {
        $intended = $request->session()->get('url.intended');

        if (! is_string($intended) || strtok($intended, '?#') !== route('passport.authorizations.authorize')) {
            return null;
        }

        parse_str((string) parse_url($intended, PHP_URL_QUERY), $query);
        $hint = $query['login_hint'] ?? null;

        if (! is_string($hint) || strlen($hint) > 255) {
            return null;
        }

        $hint = trim($hint);

        return filter_var($hint, FILTER_VALIDATE_EMAIL) !== false ? $hint : null;
    }
}
