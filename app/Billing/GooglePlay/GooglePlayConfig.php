<?php

namespace App\Billing\GooglePlay;

/**
 * Google Play settings (`config/services.php`, `google_play`). Purchases can be verified only once the instance has
 * service account credentials.
 */
class GooglePlayConfig
{
    public static function configured(): bool
    {
        return filled(self::packageName()) && self::credentials() !== null;
    }

    public static function packageName(): string
    {
        return (string) config('services.google_play.package_name');
    }

    /**
     * The shared secret Pub/Sub sends in the push URL, or null when it is not set.
     */
    public static function rtdnToken(): ?string
    {
        $token = config('services.google_play.rtdn_token');

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * The service account key (`client_email`, `private_key`, `token_uri`), from the JSON in the environment or the
     * file it names; null when neither gives a usable key.
     *
     * @return array{client_email: string, private_key: string, token_uri: string}|null
     */
    public static function credentials(): ?array
    {
        $json = config('services.google_play.service_account_json');
        $path = config('services.google_play.service_account_path');

        if (! is_string($json) || trim($json) === '') {
            $json = is_string($path) && $path !== '' && is_readable($path) ? (string) file_get_contents($path) : null;
        }

        $key = $json === null ? null : json_decode($json, true);

        if (! is_array($key) || ! is_string($key['client_email'] ?? null) || ! is_string($key['private_key'] ?? null)) {
            return null;
        }

        return [
            'client_email' => $key['client_email'],
            'private_key' => $key['private_key'],
            'token_uri' => is_string($key['token_uri'] ?? null) ? $key['token_uri'] : 'https://oauth2.googleapis.com/token',
        ];
    }
}
