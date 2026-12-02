<?php

namespace App\Billing\GooglePlay;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The Google Play Developer API over HTTP, authenticated as the service account: a JWT signed with its private key
 * (RS256, openssl) is exchanged for an access token, cached until shortly before it expires. No Google SDK.
 */
class HttpGooglePlayApi implements GooglePlayApi
{
    private const string BASE_URL = 'https://androidpublisher.googleapis.com/androidpublisher/v3/applications/';

    private const string SCOPE = 'https://www.googleapis.com/auth/androidpublisher';

    /** Seconds a signed assertion is valid (Google allows at most an hour). */
    private const int ASSERTION_TTL = 3600;

    public function subscription(string $purchaseToken): ?array
    {
        return $this->get('purchases/subscriptionsv2/tokens/'.rawurlencode($purchaseToken));
    }

    public function product(string $productId, string $purchaseToken): ?array
    {
        return $this->get('purchases/products/'.rawurlencode($productId).'/tokens/'.rawurlencode($purchaseToken));
    }

    public function acknowledgeSubscription(string $productId, string $purchaseToken): void
    {
        $this->acknowledge('purchases/subscriptions/'.rawurlencode($productId).'/tokens/'.rawurlencode($purchaseToken).':acknowledge');
    }

    public function acknowledgeProduct(string $productId, string $purchaseToken): void
    {
        $this->acknowledge('purchases/products/'.rawurlencode($productId).'/tokens/'.rawurlencode($purchaseToken).':acknowledge');
    }

    public function cancelSubscription(string $purchaseToken): void
    {
        $response = $this->send(fn (PendingRequest $request) => $request->post(
            $this->url('purchases/subscriptionsv2/tokens/'.rawurlencode($purchaseToken).':cancel'),
            ['cancellationContext' => ['cancellationType' => 'DEVELOPER_REQUESTED_STOP_PAYMENTS']],
        ));

        // Unknown, or expired long ago and no longer kept: nothing renews.
        if (in_array($response->status(), [404, 410], true)) {
            return;
        }

        $this->ensureSuccessful($response);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function get(string $path): ?array
    {
        $response = $this->send(fn (PendingRequest $request) => $request->get($this->url($path)));

        // 400 (malformed or not this package's token), 404 (unknown) and 410 (expired long ago, no longer kept).
        if (in_array($response->status(), [400, 404, 410], true)) {
            return null;
        }

        $this->ensureSuccessful($response);

        return (array) $response->json();
    }

    private function acknowledge(string $path): void
    {
        $this->ensureSuccessful($this->send(fn (PendingRequest $request) => $request->post($this->url($path), (object) [])));
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call): Response
    {
        try {
            return $call(Http::withToken($this->accessToken())->acceptJson()->connectTimeout(5)->timeout(15));
        } catch (ConnectionException $e) {
            throw new GooglePlayUnavailable('Google Play could not be reached: '.$e->getMessage(), previous: $e);
        }
    }

    private function ensureSuccessful(Response $response): void
    {
        if ($response->failed()) {
            throw new GooglePlayUnavailable("Google Play answered {$response->status()}: ".$response->body());
        }
    }

    private function url(string $path): string
    {
        return self::BASE_URL.rawurlencode(GooglePlayConfig::packageName()).'/'.$path;
    }

    /**
     * An OAuth access token for the service account, cached until a minute before it expires.
     */
    private function accessToken(): string
    {
        $credentials = GooglePlayConfig::credentials() ?? throw new GooglePlayUnavailable('Google Play is not configured.');
        $cacheKey = 'google-play:access-token:'.hash('sha256', $credentials['client_email']);

        $cached = Cache::get($cacheKey);

        if (is_string($cached)) {
            return $cached;
        }

        try {
            $response = Http::asForm()->acceptJson()->connectTimeout(5)->timeout(15)->post($credentials['token_uri'], [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $this->assertion($credentials),
            ]);
        } catch (ConnectionException $e) {
            throw new GooglePlayUnavailable('Google OAuth could not be reached: '.$e->getMessage(), previous: $e);
        }

        $token = $response->json('access_token');

        if ($response->failed() || ! is_string($token)) {
            throw new GooglePlayUnavailable("Google OAuth refused the service account ({$response->status()}): ".$response->body());
        }

        Cache::put($cacheKey, $token, max(60, (int) $response->json('expires_in', 3600) - 60));

        return $token;
    }

    /**
     * The signed JWT the token endpoint exchanges for an access token (RFC 7523).
     *
     * @param  array{client_email: string, private_key: string, token_uri: string}  $credentials
     */
    private function assertion(array $credentials): string
    {
        $now = time();
        $segments = [
            $this->base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
            $this->base64Url((string) json_encode([
                'iss' => $credentials['client_email'],
                'scope' => self::SCOPE,
                'aud' => $credentials['token_uri'],
                'iat' => $now,
                'exp' => $now + self::ASSERTION_TTL,
            ])),
        ];

        $key = openssl_pkey_get_private($credentials['private_key']);

        if ($key === false || ! openssl_sign(implode('.', $segments), $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new GooglePlayUnavailable('The Google Play service account key cannot sign.');
        }

        return implode('.', [...$segments, $this->base64Url($signature)]);
    }

    private function base64Url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
