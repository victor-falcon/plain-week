<?php

namespace App\Agents;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Laravel\Passport\Client;
use Symfony\Component\HttpFoundation\Response;

/**
 * The OAuth consent card an MCP client (Claude, …) or a native app sends the user to: the
 * Inertia page `oauth/authorize`, with what it needs to post Passport's
 * approve and deny forms.
 */
final class AuthorizationPage
{
    /**
     * @param  array<string, mixed>  $parameters  Passport's: client, user, scopes, request, authToken
     */
    public static function render(array $parameters): Response
    {
        /** @var Client $client */
        $client = $parameters['client'];
        /** @var Request $request */
        $request = $parameters['request'];

        $redirectUri = $request->query('redirect_uri');

        // No `account` prop: it would replace the shared one (the plan, `User::accountSummary()`), and without its
        // `hasAccess` the client would sync a planless account, get a 402 and leave for the paywall. The card reads the
        // signed-in user from the shared `auth.user`.
        return Inertia::render('oauth/authorize', [
            'client' => [
                'id' => (string) $client->getKey(),
                'name' => $client->name,
            ],
            // Where the browser goes after Approve or Deny, so the user can tell a look-alike app.
            'redirectHost' => is_string($redirectUri) ? self::redirectHost($redirectUri) : null,
            'state' => $request->query('state'),
            'authToken' => $parameters['authToken'],
            // The forms are plain HTML posts (Passport answers with a redirect to the client), so they carry the token.
            'csrfToken' => csrf_token(),
        ])->toResponse($request);
    }

    /**
     * The host of a web or loopback redirect (`claude.ai`, `127.0.0.1`). A native app's private-use scheme keeps its
     * scheme (`plainweek://oauth`), since the host alone (`oauth`) says nothing.
     */
    private static function redirectHost(string $redirectUri): ?string
    {
        $scheme = parse_url($redirectUri, PHP_URL_SCHEME);
        $host = parse_url($redirectUri, PHP_URL_HOST);
        $host = is_string($host) ? $host : '';

        if (in_array($scheme, ['http', 'https'], true)) {
            return $host !== '' ? $host : null;
        }

        return is_string($scheme) ? $scheme.'://'.$host : null;
    }
}
