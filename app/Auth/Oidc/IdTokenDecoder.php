<?php

namespace App\Auth\Oidc;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\HttpClientException;
use Throwable;
use UnexpectedValueException;

/**
 * Verifies an ID token's signature against the issuer's JWKS (and `exp`, `iat`, `nbf`, with some clock skew) and
 * returns its claims. The caller checks the rest (`iss`, `aud`, `nonce`...). Used by the single sign-on driver
 * (`OidcProvider`) and the native sign-in (`App\Auth\Native\VerifyIdToken`).
 */
final class IdTokenDecoder
{
    /** Seconds of clock skew allowed when checking `exp`, `iat` and `nbf`. */
    private const int LEEWAY = 60;

    /**
     * An unknown key id refreshes the cached key set once, for a key the issuer rotated in since.
     *
     * @return array<string, mixed>
     *
     * @throws OidcException for a token that does not verify, or a broken discovery document
     * @throws HttpClientException when the discovery document or the keys could not be fetched
     */
    public static function decode(string $idToken, OidcDiscovery $discovery): array
    {
        $previousLeeway = JWT::$leeway;
        JWT::$leeway = self::LEEWAY;

        try {
            try {
                $payload = JWT::decode($idToken, self::keys($discovery, refresh: false));
            } catch (UnexpectedValueException $e) {
                if (! str_contains($e->getMessage(), '"kid"')) {
                    throw $e;
                }

                $payload = JWT::decode($idToken, self::keys($discovery, refresh: true));
            }
        } catch (OidcException|HttpClientException $e) {
            // Not the token's fault: the issuer's discovery document or keys could not be fetched.
            throw $e;
        } catch (Throwable $e) {
            throw new OidcException('The ID token is invalid: '.$e->getMessage(), previous: $e);
        } finally {
            JWT::$leeway = $previousLeeway;
        }

        return json_decode((string) json_encode($payload), true);
    }

    /**
     * @return array<string, Key>
     */
    private static function keys(OidcDiscovery $discovery, bool $refresh): array
    {
        // The algorithm for keys that don't name theirs: the issuer's first asymmetric one. `none` and the HMAC ones
        // (signed with the client secret) are never accepted.
        $algorithm = collect($discovery->supported('id_token_signing_alg_values_supported'))
            ->first(fn (string $alg) => $alg !== 'none' && ! str_starts_with($alg, 'HS')) ?? 'RS256';

        return JWK::parseKeySet($discovery->jwks($refresh), $algorithm);
    }
}
