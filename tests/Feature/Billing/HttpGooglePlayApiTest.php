<?php

use App\Billing\GooglePlay\GooglePlayConfig;
use App\Billing\GooglePlay\GooglePlayUnavailable;
use App\Billing\GooglePlay\HttpGooglePlayApi;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

const PLAY_API = 'https://androidpublisher.googleapis.com/androidpublisher/v3/applications/com.victorfalcon.plainweek/purchases/';

beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $private);
    $this->publicKey = openssl_pkey_get_details($key)['key'];

    config([
        'services.google_play.package_name' => 'com.victorfalcon.plainweek',
        'services.google_play.service_account_json' => json_encode([
            'client_email' => 'play@plain-week.iam.gserviceaccount.com',
            'private_key' => $private,
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ]),
    ]);

    Http::preventStrayRequests();
});

function fakeGoogleToken(): array
{
    return ['https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3599, 'token_type' => 'Bearer'])];
}

test('it signs in as the service account with a JWT and asks for the subscription with the access token', function () {
    Http::fake([
        ...fakeGoogleToken(),
        PLAY_API.'subscriptionsv2/tokens/*' => Http::response(['subscriptionState' => 'SUBSCRIPTION_STATE_ACTIVE']),
    ]);

    expect((new HttpGooglePlayApi)->subscription('token/with+chars'))->toBe(['subscriptionState' => 'SUBSCRIPTION_STATE_ACTIVE']);

    Http::assertSent(function (Request $request) {
        if ($request->url() !== 'https://oauth2.googleapis.com/token') {
            return false;
        }

        expect($request['grant_type'])->toBe('urn:ietf:params:oauth:grant-type:jwt-bearer');
        [$header, $claims, $signature] = explode('.', $request['assertion']);
        $decode = fn (string $part) => base64_decode(strtr($part, '-_', '+/'));

        expect(json_decode($decode($header), true))->toBe(['alg' => 'RS256', 'typ' => 'JWT'])
            ->and(json_decode($decode($claims), true))->toMatchArray([
                'iss' => 'play@plain-week.iam.gserviceaccount.com',
                'scope' => 'https://www.googleapis.com/auth/androidpublisher',
                'aud' => 'https://oauth2.googleapis.com/token',
            ])
            ->and(openssl_verify("{$header}.{$claims}", $decode($signature), $this->publicKey, OPENSSL_ALGO_SHA256))->toBe(1);

        return true;
    });

    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && $request->url() === PLAY_API.'subscriptionsv2/tokens/token%2Fwith%2Bchars'
        && $request->hasHeader('Authorization', 'Bearer ya29.test'));
});

test('the access token is cached', function () {
    Cache::flush();
    Http::fake([...fakeGoogleToken(), PLAY_API.'*' => Http::response(['purchaseState' => 0])]);

    $api = new HttpGooglePlayApi;
    $api->product('plainweek_lifetime', 'a');
    $api->product('plainweek_lifetime', 'b');

    Http::assertSentCount(3);
    Http::assertSent(fn (Request $request) => $request->url() === PLAY_API.'products/plainweek_lifetime/tokens/b');
});

test('acknowledging posts to the acknowledge endpoints', function () {
    Http::fake([...fakeGoogleToken(), PLAY_API.'*' => Http::response('')]);

    $api = new HttpGooglePlayApi;
    $api->acknowledgeSubscription('plainweek_monthly', 'tok');
    $api->acknowledgeProduct('plainweek_lifetime', 'tok');

    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->url() === PLAY_API.'subscriptions/plainweek_monthly/tokens/tok:acknowledge');
    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->url() === PLAY_API.'products/plainweek_lifetime/tokens/tok:acknowledge');
});

test('cancelling posts to subscriptionsv2 cancel as the developer, and a subscription Google forgot needs nothing', function (int $status) {
    Http::fake([...fakeGoogleToken(), PLAY_API.'*' => Http::response($status === 200 ? '' : ['error' => ['code' => $status]], $status)]);

    (new HttpGooglePlayApi)->cancelSubscription('token/with+chars');

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === PLAY_API.'subscriptionsv2/tokens/token%2Fwith%2Bchars:cancel'
        && $request['cancellationContext'] === ['cancellationType' => 'DEVELOPER_REQUESTED_STOP_PAYMENTS']);
})->with([200, 404, 410]);

test('a cancel Google refuses throws GooglePlayUnavailable', function (Closure $response) {
    Http::fake([...fakeGoogleToken(), PLAY_API.'*' => $response]);

    (new HttpGooglePlayApi)->cancelSubscription('tok');
})->throws(GooglePlayUnavailable::class)->with([
    'bad request' => fn () => fn () => Http::response('', 400),
    'permission denied' => fn () => fn () => Http::response('', 403),
    'unreachable' => fn () => fn () => throw new ConnectionException('timeout'),
]);

test('an unknown purchase is null', function (int $status) {
    Http::fake([...fakeGoogleToken(), PLAY_API.'*' => Http::response(['error' => ['code' => $status]], $status)]);

    expect((new HttpGooglePlayApi)->subscription('tok'))->toBeNull();
})->with([400, 404, 410]);

test('other failures throw GooglePlayUnavailable', function (Closure $response) {
    Http::fake([...fakeGoogleToken(), PLAY_API.'*' => $response]);

    (new HttpGooglePlayApi)->subscription('tok');
})->throws(GooglePlayUnavailable::class)->with([
    'server error' => fn () => fn () => Http::response('', 500),
    'permission denied' => fn () => fn () => Http::response('', 401),
    'unreachable' => fn () => fn () => throw new ConnectionException('timeout'),
]);

test('a refused service account throws GooglePlayUnavailable', function () {
    Http::fake(['https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);

    (new HttpGooglePlayApi)->subscription('tok');
})->throws(GooglePlayUnavailable::class);

test('the key can also come from a file, and without one it is not configured', function () {
    $path = tempnam(sys_get_temp_dir(), 'play');
    file_put_contents($path, (string) config('services.google_play.service_account_json'));
    config(['services.google_play.service_account_json' => null, 'services.google_play.service_account_path' => $path]);

    expect(GooglePlayConfig::configured())->toBeTrue();

    config(['services.google_play.service_account_path' => '/nonexistent.json']);
    expect(GooglePlayConfig::configured())->toBeFalse();

    unlink($path);
});
