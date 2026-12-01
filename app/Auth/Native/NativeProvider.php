<?php

namespace App\Auth\Native;

use App\Auth\Oidc\Oidc;
use App\Auth\Oidc\OidcDiscovery;

/**
 * An identity provider the native apps sign in with through its platform SDK (config/native_sign_in.php).
 */
enum NativeProvider: string
{
    case Apple = 'apple';
    case Google = 'google';

    /**
     * Configured with at least one client id, and the instance is not limited to its own IdP (`OIDC_ONLY`).
     */
    public function enabled(): bool
    {
        return $this->clientIds() !== [] && ! Oidc::only();
    }

    /**
     * The audiences an ID token may be issued to.
     *
     * @return list<string>
     */
    public function clientIds(): array
    {
        $ids = config("native_sign_in.{$this->value}.client_ids");

        return is_array($ids) ? array_values(array_filter($ids, fn (mixed $id) => is_string($id) && $id !== '')) : [];
    }

    /**
     * The issuer whose discovery document names the signing keys.
     */
    public function discovery(): OidcDiscovery
    {
        return new OidcDiscovery(match ($this) {
            self::Apple => 'https://appleid.apple.com',
            self::Google => 'https://accounts.google.com',
        });
    }

    /**
     * The `iss` values its ID tokens carry (Google also issues them without the scheme).
     *
     * @return list<string>
     */
    public function issuers(): array
    {
        return match ($this) {
            self::Apple => ['https://appleid.apple.com'],
            self::Google => ['https://accounts.google.com', 'accounts.google.com'],
        };
    }

    /**
     * Which providers are on, for `GET /api/v1/auth/providers`.
     *
     * @return array<string, bool>
     */
    public static function availability(): array
    {
        $availability = [];

        foreach (self::cases() as $provider) {
            $availability[$provider->value] = $provider->enabled();
        }

        return $availability;
    }
}
