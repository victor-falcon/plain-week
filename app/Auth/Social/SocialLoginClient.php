<?php

namespace App\Auth\Social;

use App\Auth\Native\NativeProvider;
use App\Auth\Oidc\OidcException;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Http;

/**
 * The authorization code flow with Google and Apple on the web: the URL that sends the browser there, and the code
 * exchanged for the ID token (which `App\Auth\Native\VerifyIdToken` then checks). Endpoints come from each provider's
 * discovery document. Apple's client secret is a short-lived ES256 JWT signed with the Sign in with Apple key.
 */
final class SocialLoginClient
{
    /** How long Apple accepts a client secret (it allows up to six months; one token request needs minutes). */
    private const int APPLE_SECRET_TTL = 300;

    /**
     * @param  bool  $chooseAccount  Ask Google to show its account chooser even with one session (a re-authentication).
     *
     * @throws OidcException|HttpClientException when the discovery document can't be read
     */
    public function authorizationUrl(NativeProvider $provider, string $state, string $nonce, bool $chooseAccount = false): string
    {
        $parameters = [
            'client_id' => SocialLogin::clientId($provider),
            'redirect_uri' => self::redirectUri($provider),
            'response_type' => 'code',
            'state' => $state,
            'nonce' => $nonce,
            ...match ($provider) {
                NativeProvider::Google => ['scope' => 'openid email profile', ...($chooseAccount ? ['prompt' => 'select_account'] : [])],
                // Asking for the name or email makes Apple post the result back (`form_post`).
                NativeProvider::Apple => ['scope' => 'name email', 'response_mode' => 'form_post'],
            },
        ];

        return $this->endpoint($provider, 'authorization_endpoint').'?'.http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Exchanges the authorization code for the provider's ID token.
     *
     * @throws OidcException|HttpClientException
     */
    public function idToken(NativeProvider $provider, string $code): string
    {
        $response = Http::acceptJson()->asForm()->timeout(10)->post($this->endpoint($provider, 'token_endpoint'), [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::redirectUri($provider),
            'client_id' => SocialLogin::clientId($provider),
            'client_secret' => self::clientSecret($provider),
        ])->throw()->json();

        $idToken = is_array($response) ? ($response['id_token'] ?? null) : null;

        if (! is_string($idToken) || $idToken === '') {
            throw new OidcException("The {$provider->value} token response has no id_token.");
        }

        return $idToken;
    }

    public static function redirectUri(NativeProvider $provider): string
    {
        return route('social.callback', ['provider' => $provider->value]);
    }

    private static function clientSecret(NativeProvider $provider): string
    {
        if ($provider === NativeProvider::Google) {
            return config()->string('social_login.google.client_secret');
        }

        $now = time();

        return JWT::encode([
            'iss' => config()->string('social_login.apple.team_id'),
            'iat' => $now,
            'exp' => $now + self::APPLE_SECRET_TTL,
            'aud' => 'https://appleid.apple.com',
            'sub' => SocialLogin::clientId($provider),
        ], config()->string('social_login.apple.private_key'), 'ES256', config()->string('social_login.apple.key_id'));
    }

    private function endpoint(NativeProvider $provider, string $name): string
    {
        return $provider->discovery()->endpoint($name)
            ?? throw new OidcException("The {$provider->value} discovery document has no {$name}.");
    }
}
