<?php

namespace App\Auth\Native;

use App\Auth\Oidc\IdTokenDecoder;
use App\Auth\Oidc\OidcException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;

/**
 * Verifies an ID token the app got from Sign in with Apple or Google Sign-In: the signature against the provider's
 * JWKS, `exp`/`iat`, `iss`, `aud` (and `azp` when there are several audiences) in the configured client ids, a
 * subject, and the nonce when the app sent one. The web sign-in (`App\Http\Controllers\Auth\SocialLoginController`)
 * passes its own client id as the only audience. A token is accepted once: a copy sent again (intercepted, leaked
 * from a log) is refused until it expires.
 */
final class VerifyIdToken
{
    /**
     * @param  list<string>|null  $audiences  The client ids the token may be issued to; the apps' (config/native_sign_in.php) by default.
     *
     * @throws NativeSignInRefused
     */
    public function __invoke(NativeProvider $provider, string $idToken, ?string $nonce = null, ?array $audiences = null): NativeIdentity
    {
        try {
            $claims = IdTokenDecoder::decode($idToken, $provider->discovery());
        } catch (HttpClientException $e) {
            report($e);

            throw new NativeSignInRefused(NativeSignInRefused::PROVIDER_UNAVAILABLE, "Could not reach {$provider->value} to check the token.");
        } catch (OidcException) {
            throw new NativeSignInRefused(NativeSignInRefused::INVALID_TOKEN, 'The ID token is invalid or expired.');
        }

        if (! in_array($claims['iss'] ?? null, $provider->issuers(), true)) {
            throw new NativeSignInRefused(NativeSignInRefused::INVALID_TOKEN, 'The ID token was issued by another issuer.');
        }

        $allowed = $audiences ?? $provider->clientIds();
        $audience = array_values(array_filter((array) ($claims['aud'] ?? []), 'is_string'));

        if (array_intersect($audience, $allowed) === []) {
            throw new NativeSignInRefused(NativeSignInRefused::INVALID_TOKEN, 'The ID token is for another app.');
        }

        if (count($audience) > 1 && ! in_array($claims['azp'] ?? null, $allowed, true)) {
            throw new NativeSignInRefused(NativeSignInRefused::INVALID_TOKEN, 'The ID token was issued to another party.');
        }

        // The JWT library checks `exp` only when it is there; an ID token must have it (OIDC Core 2).
        if (! is_numeric($claims['exp'] ?? null) || ! is_numeric($claims['iat'] ?? null)) {
            throw new NativeSignInRefused(NativeSignInRefused::INVALID_TOKEN, 'The ID token has no expiry or issue time.');
        }

        if (! is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
            throw new NativeSignInRefused(NativeSignInRefused::INVALID_TOKEN, 'The ID token has no subject.');
        }

        if ($nonce !== null && ! self::nonceMatches($nonce, $claims['nonce'] ?? null)) {
            throw new NativeSignInRefused(NativeSignInRefused::INVALID_TOKEN, 'The ID token nonce does not match.');
        }

        // Last, so a token refused for another reason can be fixed and sent again.
        if (! Cache::add('native-sign-in.used.'.hash('sha256', $idToken), true, Date::createFromTimestamp((int) $claims['exp'])->addMinutes(2))) {
            throw new NativeSignInRefused(NativeSignInRefused::INVALID_TOKEN, 'The ID token was already used.');
        }

        $name = $claims['name'] ?? null;

        return new NativeIdentity(
            provider: $provider,
            subject: $claims['sub'],
            email: is_string($claims['email'] ?? null) ? $claims['email'] : null,
            emailVerified: self::isTrue($claims['email_verified'] ?? false),
            name: is_string($name) && trim($name) !== '' ? trim($name) : null,
        );
    }

    /**
     * The claim is the nonce the app sent, or its SHA-256 in hex: Sign in with Apple takes the hash, Google
     * Sign-In the raw value.
     */
    private static function nonceMatches(string $nonce, mixed $claim): bool
    {
        return is_string($claim)
            && (hash_equals($claim, $nonce) || hash_equals($claim, hash('sha256', $nonce)));
    }

    /**
     * Only a real `true` counts (Apple sends the string "true").
     */
    private static function isTrue(mixed $value): bool
    {
        return $value === true || (is_string($value) && strtolower($value) === 'true');
    }
}
