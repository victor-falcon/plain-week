<?php

use App\Auth\Native\NativeProvider;
use App\Models\SocialAccount;
use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Auth\Events\Registered;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;

/*
 * POST /api/v1/auth/native: Sign in with Apple and Google from the native apps, against fake providers (discovery
 * documents and key sets served with Http::fake, ID tokens signed with a key made in the test).
 */

uses(RefreshDatabase::class);

const NATIVE_APPLE_AUDIENCE = 'es.victorfalcon.plainweek';
const NATIVE_GOOGLE_AUDIENCE = 'ios-client.apps.googleusercontent.com';

beforeEach(function () {
    usePassportKeys();

    config([
        'native_sign_in.apple.client_ids' => [NATIVE_APPLE_AUDIENCE],
        'native_sign_in.google.client_ids' => [NATIVE_GOOGLE_AUDIENCE, 'android-client.apps.googleusercontent.com'],
    ]);

    Http::fake([
        'https://appleid.apple.com/.well-known/openid-configuration' => [
            'issuer' => 'https://appleid.apple.com',
            'authorization_endpoint' => 'https://appleid.apple.com/auth/authorize',
            'token_endpoint' => 'https://appleid.apple.com/auth/token',
            'jwks_uri' => 'https://appleid.apple.com/auth/keys',
            'id_token_signing_alg_values_supported' => ['RS256'],
        ],
        'https://appleid.apple.com/auth/keys' => ['keys' => [idpKey('apple-key')['jwk']]],
        'https://accounts.google.com/.well-known/openid-configuration' => [
            'issuer' => 'https://accounts.google.com',
            'authorization_endpoint' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_endpoint' => 'https://oauth2.googleapis.com/token',
            'jwks_uri' => 'https://www.googleapis.com/oauth2/v3/certs',
            'id_token_signing_alg_values_supported' => ['RS256'],
        ],
        'https://www.googleapis.com/oauth2/v3/certs' => ['keys' => [idpKey('google-key')['jwk']]],
    ]);
});

/**
 * The public client the app registers with dynamic client registration.
 */
function nativeAppClient(): string
{
    return test()->postJson('/oauth/register', [
        'client_name' => 'Plain Week for iOS',
        'redirect_uris' => ['plainweek://oauth/callback'],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'token_endpoint_auth_method' => 'none',
    ])->assertCreated()->json('client_id');
}

/**
 * An ID token as the platform SDK returns it, signed with the provider's key unless `$kid` names another one.
 *
 * @param  array<string, mixed>  $claims
 */
function nativeIdToken(NativeProvider $provider, array $claims = [], ?string $kid = null): string
{
    $claims = [
        'iss' => $provider === NativeProvider::Apple ? 'https://appleid.apple.com' : 'https://accounts.google.com',
        'aud' => $provider === NativeProvider::Apple ? NATIVE_APPLE_AUDIENCE : NATIVE_GOOGLE_AUDIENCE,
        'sub' => "{$provider->value}-user-1",
        'email' => 'ada@example.com',
        'email_verified' => $provider === NativeProvider::Apple ? 'true' : true,
        'iat' => time(),
        'exp' => time() + 600,
        ...$claims,
    ];

    $kid ??= "{$provider->value}-key";

    return JWT::encode(array_filter($claims, fn ($value) => $value !== null), idpKey($kid)['private'], 'RS256', $kid);
}

/**
 * @param  array<string, mixed>  $body
 */
function nativeSignIn(array $body): TestResponse
{
    return test()->postJson(route('api.auth.native'), $body);
}

test('the providers endpoint says which providers are on', function () {
    $this->getJson(route('api.auth.providers'))
        ->assertOk()
        ->assertExactJson(['providers' => ['apple' => true, 'google' => true]]);

    config(['native_sign_in.google.client_ids' => []]);

    $this->getJson(route('api.auth.providers'))->assertExactJson(['providers' => ['apple' => true, 'google' => false]]);

    // The instance's own IdP is the only way in: no native sign-in either.
    useOidc(only: true);

    $this->getJson(route('api.auth.providers'))->assertExactJson(['providers' => ['apple' => false, 'google' => false]]);
});

test('an empty client id list turns a provider off, and the default allows the official app with Apple', function () {
    expect(require config_path('native_sign_in.php'))->toBe([
        'apple' => ['client_ids' => ['es.victorfalcon.plainweek']],
        'google' => ['client_ids' => []],
    ]);
});

test('sign in with Apple creates an account with the name the app passes and returns OAuth tokens', function () {
    Event::fake([Registered::class]);
    $clientId = nativeAppClient();

    $response = nativeSignIn([
        'provider' => 'apple',
        'id_token' => nativeIdToken(NativeProvider::Apple),
        'client_id' => $clientId,
        'name' => 'Ada Lovelace',
    ])->assertOk();

    expect($response->json())->toHaveKeys(['token_type', 'access_token', 'refresh_token', 'expires_in'])
        ->and($response->json('token_type'))->toBe('Bearer');

    $user = User::query()->sole();
    expect($user->name)->toBe('Ada Lovelace')
        ->and($user->email)->toBe('ada@example.com')
        ->and($user->password)->toBeNull()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->socialAccounts()->sole()->only(['provider', 'subject']))
        ->toBe(['provider' => NativeProvider::Apple, 'subject' => 'apple-user-1']);
    Event::assertDispatched(Registered::class);

    // The token works on the app API, and it is listed for its app in Settings › Agents & apps.
    $this->getJson(route('api.me'), ['Authorization' => 'Bearer '.$response->json('access_token')])
        ->assertOk()
        ->assertJsonPath('user.email', 'ada@example.com');
    expect(Passport::token()->newQuery()->sole()->client_id)->toBe($clientId);

    // The refresh token works at /oauth/token, as after the browser flow.
    app('auth')->forgetGuards();
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $response->json('refresh_token'),
        'client_id' => $clientId,
    ])->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
});

test('a later sign-in finds the linked account by its subject, even with another email', function () {
    $clientId = nativeAppClient();
    nativeSignIn(['provider' => 'apple', 'id_token' => nativeIdToken(NativeProvider::Apple), 'client_id' => $clientId, 'name' => 'Ada'])->assertOk();

    nativeSignIn([
        'provider' => 'apple',
        'id_token' => nativeIdToken(NativeProvider::Apple, ['email' => 'relay@privaterelay.appleid.com']),
        'client_id' => $clientId,
        'name' => 'Someone Else',
    ])->assertOk();

    expect(User::query()->sole()->only(['name', 'email']))->toBe(['name' => 'Ada', 'email' => 'ada@example.com']);
});

test('without a name the account is named after the email', function () {
    nativeSignIn(['provider' => 'apple', 'id_token' => nativeIdToken(NativeProvider::Apple), 'client_id' => nativeAppClient()])
        ->assertOk();

    expect(User::query()->sole()->name)->toBe('ada');
});

test('sign in with Google links an existing account with the verified email', function () {
    $user = User::factory()->create(['email' => 'Ada@Example.com']);

    nativeSignIn(['provider' => 'google', 'id_token' => nativeIdToken(NativeProvider::Google, ['name' => 'Google Ada']), 'client_id' => nativeAppClient()])
        ->assertOk();

    expect(User::query()->count())->toBe(1)
        ->and($user->fresh()->name)->not->toBe('Google Ada')
        ->and($user->fresh()->password)->not->toBeNull()
        ->and($user->socialAccounts()->sole()->only(['provider', 'subject']))
        ->toBe(['provider' => NativeProvider::Google, 'subject' => 'google-user-1']);
});

test('linking an account whose email was never verified drops the credentials set before', function () {
    $user = User::factory()->unverified()->create(['email' => 'ada@example.com']);
    $oldToken = personalToken($user);

    nativeSignIn(['provider' => 'apple', 'id_token' => nativeIdToken(NativeProvider::Apple), 'client_id' => nativeAppClient()])
        ->assertOk();

    $user->refresh();
    expect($user->password)->toBeNull()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(Passport::token()->newQuery()->where('user_id', $user->id)->count())->toBe(1);

    app('auth')->forgetGuards();
    $this->getJson(route('api.me'), ['Authorization' => "Bearer {$oldToken}"])->assertUnauthorized();
});

test('Google accepts the issuer without the scheme and any configured audience', function () {
    nativeSignIn([
        'provider' => 'google',
        'id_token' => nativeIdToken(NativeProvider::Google, ['iss' => 'accounts.google.com', 'aud' => 'android-client.apps.googleusercontent.com']),
        'client_id' => nativeAppClient(),
    ])->assertOk();
});

test('the nonce must match when the app sends one, raw or as its SHA-256', function () {
    $clientId = nativeAppClient();
    $nonce = Str::random(32);

    nativeSignIn(['provider' => 'apple', 'id_token' => nativeIdToken(NativeProvider::Apple, ['nonce' => hash('sha256', $nonce)]), 'client_id' => $clientId, 'nonce' => $nonce])
        ->assertOk();
    nativeSignIn(['provider' => 'google', 'id_token' => nativeIdToken(NativeProvider::Google, ['nonce' => $nonce]), 'client_id' => $clientId, 'nonce' => $nonce])
        ->assertOk();

    nativeSignIn(['provider' => 'apple', 'id_token' => nativeIdToken(NativeProvider::Apple, ['nonce' => 'another']), 'client_id' => $clientId, 'nonce' => $nonce])
        ->assertUnauthorized()
        ->assertJsonPath('error', 'invalid_token');
    nativeSignIn(['provider' => 'apple', 'id_token' => nativeIdToken(NativeProvider::Apple), 'client_id' => $clientId, 'nonce' => $nonce])
        ->assertUnauthorized()
        ->assertJsonPath('error', 'invalid_token');
});

test('invalid ID tokens are refused without touching any account', function (string $token) {
    nativeSignIn(['provider' => 'apple', 'id_token' => $token, 'client_id' => nativeAppClient()])
        ->assertUnauthorized()
        ->assertJsonPath('error', 'invalid_token');

    expect(User::query()->count())->toBe(0)
        ->and(Passport::token()->newQuery()->count())->toBe(0);
})->with([
    'expired' => fn () => nativeIdToken(NativeProvider::Apple, ['iat' => time() - 7200, 'exp' => time() - 3600]),
    'wrong audience' => fn () => nativeIdToken(NativeProvider::Apple, ['aud' => 'com.someone.else']),
    'several audiences, azp not ours' => fn () => nativeIdToken(NativeProvider::Apple, ['aud' => [NATIVE_APPLE_AUDIENCE, 'com.someone.else'], 'azp' => 'com.someone.else']),
    'wrong issuer' => fn () => nativeIdToken(NativeProvider::Apple, ['iss' => 'https://evil.test']),
    'Google token sent as Apple' => fn () => nativeIdToken(NativeProvider::Google, ['aud' => NATIVE_APPLE_AUDIENCE]),
    'unknown signing key' => fn () => nativeIdToken(NativeProvider::Apple, kid: 'forged-key'),
    'no expiry' => fn () => nativeIdToken(NativeProvider::Apple, ['exp' => null]),
    'no subject' => fn () => nativeIdToken(NativeProvider::Apple, ['sub' => null]),
    'not a JWT' => fn () => 'not-a-jwt',
    'unsigned' => fn () => base64url('{"alg":"none","typ":"JWT"}').'.'.base64url((string) json_encode(['iss' => 'https://appleid.apple.com', 'aud' => NATIVE_APPLE_AUDIENCE, 'sub' => 'x', 'exp' => time() + 600, 'iat' => time()])).'.',
]);

test('an unknown, revoked, confidential or personal access client is refused before the token is checked', function (string $clientId) {
    nativeSignIn(['provider' => 'apple', 'id_token' => nativeIdToken(NativeProvider::Apple), 'client_id' => $clientId])
        ->assertUnauthorized()
        ->assertJsonPath('error', 'invalid_client');

    expect(User::query()->count())->toBe(0);
})->with([
    'unknown' => fn () => (string) Str::uuid(),
    'revoked' => function () {
        $id = nativeAppClient();
        Passport::client()->newQuery()->whereKey($id)->update(['revoked' => true]);

        return $id;
    },
    'confidential' => fn () => (string) Passport::client()->forceCreate([
        'name' => 'Server', 'secret' => 'secret', 'provider' => 'users', 'redirect_uris' => ['https://server.test/cb'],
        'grant_types' => ['authorization_code', 'refresh_token'], 'revoked' => false,
    ])->getKey(),
    'personal access' => fn () => (string) Passport::client()->forceCreate([
        'name' => 'Personal', 'secret' => null, 'provider' => 'users', 'redirect_uris' => [],
        'grant_types' => ['personal_access'], 'revoked' => false,
    ])->getKey(),
]);

test('a provider without client ids answers 404', function () {
    config(['native_sign_in.google.client_ids' => []]);

    nativeSignIn(['provider' => 'google', 'id_token' => nativeIdToken(NativeProvider::Google), 'client_id' => nativeAppClient()])
        ->assertNotFound()
        ->assertJsonPath('error', 'provider_disabled');
});

test('the request is validated', function () {
    nativeSignIn(['provider' => 'facebook', 'client_id' => 'x'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['provider', 'id_token']);
});

test('identities we do not sign in are refused with a reason', function (array $claims, ?Closure $setup, string $reason) {
    $setup?->__invoke();

    nativeSignIn(['provider' => 'apple', 'id_token' => nativeIdToken(NativeProvider::Apple, $claims), 'client_id' => nativeAppClient()])
        ->assertForbidden()
        ->assertJsonPath('error', $reason);

    expect(Passport::token()->newQuery()->count())->toBe(0)
        ->and(SocialAccount::query()->where('subject', 'apple-user-1')->exists())->toBeFalse();
})->with([
    'no email' => [['email' => null], null, 'missing_email'],
    'unverified email of an existing account' => [['email_verified' => 'false'], fn () => User::factory()->create(['email' => 'ada@example.com']), 'unverified_email'],
    'existing account linked to another Apple ID' => [[], function () {
        User::factory()->create(['email' => 'ada@example.com'])
            ->socialAccounts()->create(['provider' => NativeProvider::Apple, 'subject' => 'another-apple-user']);
    }, 'linked_elsewhere'],
    'sign-up closed' => [[], function () {
        config(['auth.registration.enabled' => false]);
        User::factory()->create();
    }, 'registration_closed'],
    'two-factor on, not linked yet' => [[], fn () => User::factory()->create([
        'email' => 'ada@example.com',
        'two_factor_secret' => encrypt('secret'),
        'two_factor_confirmed_at' => now(),
    ]), 'two_factor_required'],
]);

test('no account is created for an email the provider did not verify', function () {
    nativeSignIn(['provider' => 'google', 'id_token' => nativeIdToken(NativeProvider::Google, ['email_verified' => false]), 'client_id' => nativeAppClient()])
        ->assertForbidden()
        ->assertJsonPath('error', 'unverified_email');

    expect(User::query()->count())->toBe(0);
});

test('an ID token is accepted only once', function () {
    $clientId = nativeAppClient();
    $token = nativeIdToken(NativeProvider::Apple);

    nativeSignIn(['provider' => 'apple', 'id_token' => $token, 'client_id' => $clientId])->assertOk();
    nativeSignIn(['provider' => 'apple', 'id_token' => $token, 'client_id' => $clientId])
        ->assertUnauthorized()
        ->assertJsonPath('error', 'invalid_token');

    expect(Passport::token()->newQuery()->count())->toBe(1);
});

test('a provider that cannot be reached answers 503, not an invalid token', function () {
    Cache::flush();
    Http::swap(new Factory);
    Http::fake(['*' => Http::response('down', 503)]);

    nativeSignIn(['provider' => 'apple', 'id_token' => nativeIdToken(NativeProvider::Apple), 'client_id' => nativeAppClient()])
        ->assertServiceUnavailable()
        ->assertJsonPath('error', 'temporarily_unavailable');
});

test('a made-up key id refreshes the cached keys at most once a minute', function () {
    $clientId = nativeAppClient();

    foreach (range(1, 3) as $_) {
        nativeSignIn(['provider' => 'apple', 'id_token' => nativeIdToken(NativeProvider::Apple, kid: 'forged-key'), 'client_id' => $clientId])
            ->assertUnauthorized();
    }

    // The discovery document, the keys, and one forced refresh of the keys; then the cooldown holds.
    Http::assertSentCount(3);
});

test('native sign-in is throttled per IP', function () {
    $clientId = nativeAppClient();

    for ($i = 0; $i < 20; $i++) {
        nativeSignIn(['provider' => 'apple', 'id_token' => 'not-a-jwt', 'client_id' => $clientId])->assertUnauthorized();
    }

    nativeSignIn(['provider' => 'apple', 'id_token' => 'not-a-jwt', 'client_id' => $clientId])->assertTooManyRequests();
});

test('the social account goes with the user', function () {
    nativeSignIn(['provider' => 'apple', 'id_token' => nativeIdToken(NativeProvider::Apple), 'client_id' => nativeAppClient()])->assertOk();

    User::query()->sole()->delete();

    expect(SocialAccount::query()->count())->toBe(0);
});
