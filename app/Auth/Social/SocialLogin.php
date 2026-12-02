<?php

namespace App\Auth\Social;

use App\Auth\Native\NativeProvider;
use App\Auth\Oidc\Oidc;
use App\Models\User;

/**
 * Sign in with Google and Sign in with Apple on the web (config/social_login.php). A provider is on once all of its
 * values are set and the instance is not limited to its own IdP (`OIDC_ONLY`). It signs into the same account as
 * the native apps' sign-in: the same `social_accounts` rows, provider names and `sub`.
 */
final class SocialLogin
{
    public static function enabled(NativeProvider $provider): bool
    {
        if (Oidc::only()) {
            return false;
        }

        $keys = match ($provider) {
            NativeProvider::Google => ['client_id', 'client_secret'],
            NativeProvider::Apple => ['client_id', 'team_id', 'key_id', 'private_key'],
        };

        foreach ($keys as $key) {
            if (blank(config("social_login.{$provider->value}.{$key}"))) {
                return false;
            }
        }

        // A key that can't be read would break every sign-in: no button rather than one that always fails.
        return $provider !== NativeProvider::Apple || self::readableKey(config()->string('social_login.apple.private_key'));
    }

    private static function readableKey(string $pem): bool
    {
        static $readable = [];

        return $readable[hash('sha256', $pem)] ??= openssl_pkey_get_private($pem) !== false;
    }

    /**
     * The web client id: the Google OAuth web client, or the Apple Services ID. The audience of its ID tokens.
     */
    public static function clientId(NativeProvider $provider): string
    {
        return config()->string("social_login.{$provider->value}.client_id");
    }

    /**
     * The providers a password-less account may re-authenticate with instead of a password (linked and on). None for
     * an account with a password: neither provider can be asked for a fresh login, so the password stays the proof.
     *
     * @return list<string>
     */
    public static function confirmProviders(User $user): array
    {
        if ($user->hasPassword()) {
            return [];
        }

        $enabled = array_values(array_filter(NativeProvider::cases(), self::enabled(...)));

        if ($enabled === []) {
            return [];
        }

        $linked = $user->socialAccounts()->whereIn('provider', $enabled)->pluck('provider')->all();

        return array_values(array_map(
            fn (NativeProvider $provider) => $provider->value,
            array_filter($enabled, fn (NativeProvider $provider) => in_array($provider, $linked, true)),
        ));
    }

    /**
     * The shared `socialLogin` prop of every page: which buttons show.
     *
     * @return array{google: bool, apple: bool}
     */
    public static function props(): array
    {
        return [
            'google' => self::enabled(NativeProvider::Google),
            'apple' => self::enabled(NativeProvider::Apple),
        ];
    }
}
