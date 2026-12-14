<?php

use App\Auth\Native\NativeProvider;
use App\Auth\RevokeCredentials;
use App\Models\SocialAccount;
use App\Models\User;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Auth\Events\Registered;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Tests\Support\Browser;

/*
 * "Continue with Google" and "Continue with Apple" on the web, against fake providers: discovery documents, key sets
 * and token endpoints served with Http::fake, ID tokens signed with a key made in the test.
 */

uses(RefreshDatabase::class);

const WEB_GOOGLE_CLIENT = 'web-client.apps.googleusercontent.com';
const WEB_APPLE_CLIENT = 'eu.plainweek.web';

/**
 * The Sign in with Apple key (.p8): an EC P-256 key pair made once.
 *
 * @return array{private: string, public: string}
 */
function appleSigningKey(): array
{
    static $key = null;

    if ($key === null) {
        $pair = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($pair, $private);
        $key = ['private' => $private, 'public' => openssl_pkey_get_details($pair)['key']];
    }

    return $key;
}

function useSocialLogin(): void
{
    config([
        'social_login.google.client_id' => WEB_GOOGLE_CLIENT,
        'social_login.google.client_secret' => 'google-secret',
        'social_login.apple.client_id' => WEB_APPLE_CLIENT,
        'social_login.apple.team_id' => '8P8586RNXG',
        'social_login.apple.key_id' => 'APPLEKEY01',
        'social_login.apple.private_key' => appleSigningKey()['private'],
    ]);
}

/**
 * The fake providers. Their token endpoint returns an ID token for the nonce of the last redirect, with `$claims`.
 *
 * @param  array<string, mixed>  $claims
 */
function fakeSocialProviders(array $claims = []): void
{
    $token = function (NativeProvider $provider) use ($claims) {
        return function () use ($provider, $claims) {
            return Http::response(['access_token' => 'at', 'token_type' => 'Bearer', 'id_token' => webIdToken($provider, $claims)]);
        };
    };

    Http::fake([
        'https://appleid.apple.com/.well-known/openid-configuration' => [
            'issuer' => 'https://appleid.apple.com',
            'authorization_endpoint' => 'https://appleid.apple.com/auth/authorize',
            'token_endpoint' => 'https://appleid.apple.com/auth/token',
            'jwks_uri' => 'https://appleid.apple.com/auth/keys',
            'id_token_signing_alg_values_supported' => ['RS256'],
        ],
        'https://appleid.apple.com/auth/keys' => ['keys' => [idpKey('apple-key')['jwk']]],
        'https://appleid.apple.com/auth/token' => $token(NativeProvider::Apple),
        'https://accounts.google.com/.well-known/openid-configuration' => [
            'issuer' => 'https://accounts.google.com',
            'authorization_endpoint' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_endpoint' => 'https://oauth2.googleapis.com/token',
            'jwks_uri' => 'https://www.googleapis.com/oauth2/v3/certs',
            'id_token_signing_alg_values_supported' => ['RS256'],
        ],
        'https://www.googleapis.com/oauth2/v3/certs' => ['keys' => [idpKey('google-key')['jwk']]],
        'https://oauth2.googleapis.com/token' => $token(NativeProvider::Google),
    ]);
}

/**
 * An ID token as the provider's token endpoint returns it to the web client.
 *
 * @param  array<string, mixed>  $claims
 */
function webIdToken(NativeProvider $provider, array $claims = []): string
{
    $claims = [
        'iss' => $provider === NativeProvider::Apple ? 'https://appleid.apple.com' : 'https://accounts.google.com',
        'aud' => $provider === NativeProvider::Apple ? WEB_APPLE_CLIENT : WEB_GOOGLE_CLIENT,
        'sub' => "{$provider->value}-user-1",
        'email' => 'ada@example.com',
        'email_verified' => $provider === NativeProvider::Apple ? 'true' : true,
        'nonce' => test()->socialNonce ?? null,
        'iat' => time(),
        'exp' => time() + 600,
        ...$claims,
    ];

    return JWT::encode(array_filter($claims, fn ($value) => $value !== null), idpKey("{$provider->value}-key")['private'], 'RS256', "{$provider->value}-key");
}

/**
 * Starts a sign-in: follows `/auth/{provider}/redirect` and returns the provider's authorization URL parameters.
 *
 * @return array<string, string>
 */
function startSocialLogin(NativeProvider $provider, bool $confirm = false): array
{
    $response = test()->get(route('social.redirect', ['provider' => $provider->value, ...($confirm ? ['confirm' => 1] : [])]));
    $response->assertRedirect();

    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);
    test()->socialNonce = $query['nonce'] ?? null;

    return $query;
}

/**
 * The provider sends the browser back: Google to the GET callback, Apple by posting the form (without the session
 * cookie, as a cross-site POST arrives), then the browser follows the 303 to the GET callback.
 *
 * @param  array<string, string>  $fields
 */
function finishSocialLogin(NativeProvider $provider, array $fields): TestResponse
{
    if ($provider === NativeProvider::Google) {
        return test()->get(route('social.callback', ['provider' => 'google', ...$fields]));
    }

    $post = test()->call('POST', '/auth/apple/callback', $fields);
    $post->assertStatus(303);
    // No session started: nothing replaces the browser's session cookie.
    expect($post->headers->getCookies())->toBe([]);

    return test()->get((string) $post->headers->get('Location'));
}

/**
 * The whole round trip, with the provider saying who the user is through `$claims`.
 *
 * @param  array<string, mixed>  $claims
 * @param  array<string, string>  $extra  More fields the provider sends back (Apple's `user`).
 */
function socialLogin(NativeProvider $provider, array $claims = [], array $extra = [], bool $confirm = false): TestResponse
{
    fakeSocialProviders($claims);
    $query = startSocialLogin($provider, $confirm);

    return finishSocialLogin($provider, ['state' => $query['state'], 'code' => 'auth-code', ...$extra]);
}

beforeEach(fn () => useSocialLogin());

describe('availability', function () {
    test('the buttons show only for a fully configured provider', function () {
        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page
            ->where('socialLogin', ['google' => true, 'apple' => true]));

        config(['social_login.google.client_secret' => null, 'social_login.apple.key_id' => null]);

        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page
            ->where('socialLogin', ['google' => false, 'apple' => false]));
    });

    test('a provider that is off answers 404 on every route', function (string $provider) {
        config(["social_login.{$provider}.client_id" => null]);

        $this->get("/auth/{$provider}/redirect")->assertNotFound();
        $this->get("/auth/{$provider}/callback")->assertNotFound();

        if ($provider === 'apple') {
            $this->post('/auth/apple/callback')->assertNotFound();
        }
    })->with(['google', 'apple']);

    test('an Apple key that cannot be read hides the button instead of failing every sign-in', function () {
        config(['social_login.apple.private_key' => "-----BEGIN PRIVATE KEY-----\nnot-a-key\n-----END PRIVATE KEY-----"]);

        $this->get('/auth/apple/redirect')->assertNotFound();
        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('socialLogin.apple', false));
    });

    test('an unknown provider is not a route', function () {
        $this->get('/auth/facebook/redirect')->assertNotFound();
    });

    test('OIDC_ONLY turns both off', function () {
        useOidc(only: true);

        $this->get('/auth/google/redirect')->assertNotFound();
        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page
            ->where('socialLogin', ['google' => false, 'apple' => false]));
    });

    test('both work in SaaS mode, unlike single sign-on', function () {
        config(['saas.enabled' => true]);
        fakeSocialProviders();

        $this->get('/auth/google/redirect')->assertRedirect();
    });

    test('the config reads the env names, and turns literal \n in the Apple key into line breaks', function () {
        $env = [
            'GOOGLE_LOGIN_CLIENT_ID' => 'g-id',
            'GOOGLE_LOGIN_CLIENT_SECRET' => 'g-secret',
            'APPLE_WEB_CLIENT_ID' => 'eu.plainweek.web',
            'APPLE_TEAM_ID' => 'TEAM',
            'APPLE_KEY_ID' => 'KEY',
            'APPLE_PRIVATE_KEY' => '-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----',
        ];

        foreach ($env as $name => $value) {
            $_ENV[$name] = $_SERVER[$name] = $value;
            putenv("{$name}={$value}");
        }

        try {
            expect(require config_path('social_login.php'))->toBe([
                'google' => ['client_id' => 'g-id', 'client_secret' => 'g-secret'],
                'apple' => [
                    'client_id' => 'eu.plainweek.web',
                    'team_id' => 'TEAM',
                    'key_id' => 'KEY',
                    'private_key' => "-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----",
                ],
            ]);
        } finally {
            foreach (array_keys($env) as $name) {
                unset($_ENV[$name], $_SERVER[$name]);
                putenv($name);
            }
        }
    });
});

describe('redirect', function () {
    test('Google: the web client, the callback URL, openid email profile, state and nonce', function () {
        fakeSocialProviders();

        $response = $this->get('/auth/google/redirect');
        $location = (string) $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        expect($location)->toStartWith('https://accounts.google.com/o/oauth2/v2/auth?')
            ->and($query)->toMatchArray([
                'client_id' => WEB_GOOGLE_CLIENT,
                'redirect_uri' => url('/auth/google/callback'),
                'response_type' => 'code',
                'scope' => 'openid email profile',
            ])
            ->and($query['state'])->toHaveLength(40)
            ->and($query['nonce'])->toHaveLength(40)
            ->and($query)->not->toHaveKey('prompt');
    });

    test('Apple: the Services ID, the return URL, name email and form_post', function () {
        fakeSocialProviders();

        $response = $this->get('/auth/apple/redirect');
        $location = (string) $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        expect($location)->toStartWith('https://appleid.apple.com/auth/authorize?')
            ->and($query)->toMatchArray([
                'client_id' => WEB_APPLE_CLIENT,
                'redirect_uri' => url('/auth/apple/callback'),
                'response_type' => 'code',
                'scope' => 'name email',
                'response_mode' => 'form_post',
            ]);
    });

    test('a signed-in user is sent home instead of to the provider', function () {
        $this->actingAs(User::factory()->create())
            ->get('/auth/google/redirect')
            ->assertRedirect(route('home'));
    });

    test('an unreachable provider sends the user back to the login page', function () {
        Http::fake(['*' => Http::response('down', 503)]);

        $this->get('/auth/google/redirect')
            ->assertRedirect(route('login'))
            ->assertSessionHas('socialError', ['provider' => 'google', 'reason' => 'failed']);
    });
});

describe('callback', function () {
    test('an account the app created logs in on the web by its sub', function (NativeProvider $provider) {
        // Created by the native sign-in: the same provider name and sub, no password.
        $user = User::factory()->create(['email' => 'app@example.com', 'password' => null]);
        $user->socialAccounts()->create(['provider' => $provider, 'subject' => "{$provider->value}-user-1"]);

        socialLogin($provider, ['email' => 'changed@example.com'])->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
        expect(SocialAccount::query()->count())->toBe(1);
    })->with([NativeProvider::Google, NativeProvider::Apple]);

    test('the Apple code is exchanged with an ES256 client secret signed with the key', function () {
        socialLogin(NativeProvider::Apple)->assertRedirect(route('home'));

        Http::assertSent(function (HttpRequest $request) {
            if ($request->url() !== 'https://appleid.apple.com/auth/token') {
                return false;
            }

            $secret = JWT::decode($request['client_secret'], new Key(appleSigningKey()['public'], 'ES256'));
            $header = json_decode(base64_decode(strtr(explode('.', $request['client_secret'])[0], '-_', '+/')), true);

            return $request['client_id'] === WEB_APPLE_CLIENT
                && $request['code'] === 'auth-code'
                && $request['grant_type'] === 'authorization_code'
                && $request['redirect_uri'] === url('/auth/apple/callback')
                && $header['kid'] === 'APPLEKEY01'
                && $secret->iss === '8P8586RNXG'
                && $secret->sub === WEB_APPLE_CLIENT
                && $secret->aud === 'https://appleid.apple.com'
                && $secret->exp - $secret->iat === 300;
        });
    });

    test('the Google code is exchanged with the web client secret', function () {
        socialLogin(NativeProvider::Google)->assertRedirect(route('home'));

        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['client_id'] === WEB_GOOGLE_CLIENT
            && $request['client_secret'] === 'google-secret'
            && $request['redirect_uri'] === url('/auth/google/callback'));
    });

    test('an existing account with the same verified email is linked', function (NativeProvider $provider) {
        $user = User::factory()->create(['email' => 'ada@example.com']);

        socialLogin($provider, ['email' => 'Ada@Example.com'])->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
        expect($user->socialAccounts()->sole()->only(['provider', 'subject']))
            ->toBe(['provider' => $provider, 'subject' => "{$provider->value}-user-1"]);
    })->with([NativeProvider::Google, NativeProvider::Apple]);

    test('an Apple private relay email is a verified email', function () {
        Event::fake([Registered::class]);

        socialLogin(NativeProvider::Apple, ['email' => 'x7k2@privaterelay.appleid.com', 'email_verified' => 'true', 'is_private_email' => 'true'])
            ->assertRedirect(route('home'));

        expect(User::query()->sole()->email)->toBe('x7k2@privaterelay.appleid.com');
    });

    test('a new account takes the name Apple sends on the first authorization', function () {
        Event::fake([Registered::class]);

        socialLogin(NativeProvider::Apple, extra: [
            'user' => json_encode(['name' => ['firstName' => 'Ada', 'lastName' => 'Lovelace'], 'email' => 'ada@example.com']),
        ])->assertRedirect(route('home'));

        $user = User::query()->sole();
        $this->assertAuthenticatedAs($user);
        expect($user->name)->toBe('Ada Lovelace')
            ->and($user->password)->toBeNull()
            ->and($user->email_verified_at)->not->toBeNull()
            ->and($user->socialAccounts()->sole()->subject)->toBe('apple-user-1');
        Event::assertDispatched(Registered::class);
    });

    test('a new Google account takes the name from the ID token', function () {
        Event::fake([Registered::class]);

        socialLogin(NativeProvider::Google, ['name' => 'Ada Lovelace'])->assertRedirect(route('home'));

        expect(User::query()->sole()->name)->toBe('Ada Lovelace');
    });

    test('no new account while registration is closed', function () {
        User::factory()->create(['email' => 'someone@example.com']);
        config(['auth.registration.enabled' => false]);

        socialLogin(NativeProvider::Google)
            ->assertRedirect(route('login'))
            ->assertSessionHas('socialError', ['provider' => 'google', 'reason' => 'registration_closed']);

        $this->assertGuest();
        expect(User::query()->count())->toBe(1);
    });

    test('cancelling at the provider says so', function (NativeProvider $provider, string $error) {
        fakeSocialProviders();
        $query = startSocialLogin($provider);

        finishSocialLogin($provider, ['state' => $query['state'], 'error' => $error])
            ->assertRedirect(route('login'))
            ->assertSessionHas('socialError', ['provider' => $provider->value, 'reason' => 'cancelled']);

        $this->assertGuest();
    })->with([
        'Google' => [NativeProvider::Google, 'access_denied'],
        'Apple' => [NativeProvider::Apple, 'user_cancelled_authorize'],
    ]);

    test('a forged or missing state is refused', function (NativeProvider $provider) {
        fakeSocialProviders();
        startSocialLogin($provider);

        finishSocialLogin($provider, ['state' => 'forged', 'code' => 'auth-code'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('socialError', ['provider' => $provider->value, 'reason' => 'failed']);

        $this->assertGuest();
        Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/token'));
    })->with([NativeProvider::Google, NativeProvider::Apple]);

    test('a callback without a redirect first is refused', function () {
        fakeSocialProviders();

        $this->get('/auth/google/callback?state=abc&code=auth-code')
            ->assertRedirect(route('login'))
            ->assertSessionHas('socialError.reason', 'failed');
    });

    test('Apple\'s posted fields are used once', function () {
        fakeSocialProviders();
        $query = startSocialLogin(NativeProvider::Apple);
        $post = $this->call('POST', '/auth/apple/callback', ['state' => $query['state'], 'code' => 'auth-code']);

        $this->get((string) $post->headers->get('Location'))->assertRedirect(route('home'));
        auth()->logout();

        $this->get((string) $post->headers->get('Location'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('socialError.reason', 'failed');
    });

    test('Apple fields too long to be real are dropped, which fails the sign-in', function () {
        fakeSocialProviders();
        $query = startSocialLogin(NativeProvider::Apple);

        finishSocialLogin(NativeProvider::Apple, ['state' => $query['state'], 'code' => str_repeat('a', 5000)])
            ->assertRedirect(route('login'))
            ->assertSessionHas('socialError.reason', 'failed');

        Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/token'));
    });

    test('an ID token for another client or with another nonce is refused', function (array $claims) {
        socialLogin(NativeProvider::Google, $claims)
            ->assertRedirect(route('login'))
            ->assertSessionHas('socialError', ['provider' => 'google', 'reason' => 'failed']);

        $this->assertGuest();
        expect(User::query()->count())->toBe(0);
    })->with([
        'the app\'s client id' => [['aud' => 'ios-client.apps.googleusercontent.com']],
        'another nonce' => [['nonce' => 'not-this-login']],
        'another issuer' => [['iss' => 'https://evil.example']],
    ]);

    test('an account with two-factor goes through the challenge', function (NativeProvider $provider) {
        Event::fake([TwoFactorAuthenticationChallenged::class]);
        $user = User::factory()->withTwoFactor()->create(['password' => null]);
        $user->socialAccounts()->create(['provider' => $provider, 'subject' => "{$provider->value}-user-1"]);

        socialLogin($provider)
            ->assertRedirect(route('two-factor.login'))
            ->assertSessionHas('login.id', $user->id)
            ->assertSessionHas('login.remember', true);

        $this->assertGuest();
        Event::assertDispatched(TwoFactorAuthenticationChallenged::class);
    })->with([NativeProvider::Google, NativeProvider::Apple]);

    test('a signed-in browser is never switched to another account', function () {
        $signedIn = User::factory()->create();
        $other = User::factory()->create(['email' => 'ada@example.com']);
        $other->socialAccounts()->create(['provider' => NativeProvider::Google, 'subject' => 'google-user-1']);
        fakeSocialProviders();
        $this->get('/auth/google/redirect');
        $query = ['state' => 'x', 'code' => 'auth-code'];

        $this->actingAs($signedIn)
            ->get(route('social.callback', ['provider' => 'google', ...$query]))
            ->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($signedIn);
    });

    test('a refusal is explained on the login page', function () {
        $this->withSession(['socialError' => ['provider' => 'apple', 'reason' => 'unverified_email']])
            ->get(route('login'))
            ->assertInertia(fn (Assert $page) => $page->where('socialError', ['provider' => 'apple', 'reason' => 'unverified_email']));
    });
});

describe('re-authentication', function () {
    test('a password-less account linked to the provider confirms there instead of a password', function (NativeProvider $provider) {
        $user = User::factory()->create(['password' => null]);
        $user->socialAccounts()->create(['provider' => $provider, 'subject' => "{$provider->value}-user-1"]);

        $this->actingAs($user)->get(route('password.confirm'))->assertInertia(fn (Assert $page) => $page
            ->where('socialConfirmProviders', [$provider->value]));

        fakeSocialProviders();
        $query = startSocialLogin($provider, confirm: true);

        if ($provider === NativeProvider::Google) {
            expect($query['prompt'])->toBe('select_account');
        }

        finishSocialLogin($provider, ['state' => $query['state'], 'code' => 'auth-code'])
            ->assertRedirect(route('profile.edit'));

        $this->assertAuthenticatedAs($user);
        expect(session('auth.password_confirmed_at'))->toBeInt();
    })->with([NativeProvider::Google, NativeProvider::Apple]);

    test('another identity at the provider does not confirm the account', function () {
        $user = User::factory()->create(['password' => null]);
        $user->socialAccounts()->create(['provider' => NativeProvider::Google, 'subject' => 'google-user-1']);

        $this->actingAs($user);

        socialLogin(NativeProvider::Google, ['sub' => 'someone-else'], confirm: true)
            ->assertRedirect(route('password.confirm'))
            ->assertSessionHas('socialError', ['provider' => 'google', 'reason' => 'wrong_account']);

        $this->assertAuthenticatedAs($user);
        expect(session('auth.password_confirmed_at'))->toBeNull();
    });

    test('an account with a password confirms with it, not with the provider', function () {
        $user = User::factory()->create();
        $user->socialAccounts()->create(['provider' => NativeProvider::Google, 'subject' => 'google-user-1']);

        $this->actingAs($user)->get(route('password.confirm'))->assertInertia(fn (Assert $page) => $page
            ->where('socialConfirmProviders', []));

        socialLogin(NativeProvider::Google, confirm: true)
            ->assertRedirect(route('password.confirm'))
            ->assertSessionHas('socialError.reason', 'failed');

        expect(session('auth.password_confirmed_at'))->toBeNull();
    });

    test('the profile page lists the providers a password-less account can confirm with', function () {
        $user = User::factory()->create(['password' => null]);
        $user->socialAccounts()->create(['provider' => NativeProvider::Apple, 'subject' => 'apple-user-1']);
        $user->socialAccounts()->create(['provider' => NativeProvider::Google, 'subject' => 'google-user-1']);
        config(['social_login.google.client_id' => null]);

        $this->actingAs($user)->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page
            ->where('socialConfirmProviders', ['apple']));
    });
});

describe('staying signed in', function () {
    test('the browser is still signed in three days later', function (NativeProvider $provider) {
        Browser::useDatabaseSessions();
        $browser = Browser::after($this, socialLogin($provider)->assertRedirect(route('home')));

        $this->travel(3)->days();

        $browser->get(route('profile.edit'))->assertOk();
        $browser->getJson(route('sync.pull'))->assertOk();
    })->with([NativeProvider::Google, NativeProvider::Apple]);

    // The root cause of sign-outs after two hours: the guard refused the remember cookie of an account without a
    // password, so a Google or Apple account was signed out when its session expired.
    test('the remember cookie signs the browser in again once its session is gone', function (NativeProvider $provider) {
        Browser::useDatabaseSessions();
        $browser = Browser::after($this, socialLogin($provider)->assertRedirect(route('home')));

        expect(User::sole()->hasPassword())->toBeFalse()
            ->and($browser->rememberCookie()->getExpiresTime())->toBeGreaterThan(now()->addDays(30)->getTimestamp());

        DB::table('sessions')->delete();
        $this->travel(8)->days();

        $browser->getJson(route('sync.pull'))->assertOk();
        $browser->get(route('profile.edit'))->assertOk();
        $this->assertDatabaseHas('sessions', ['user_id' => User::sole()->id]);
    })->with([NativeProvider::Google, NativeProvider::Apple]);

    test('setting a password keeps the remember cookie working in this browser', function () {
        Browser::useDatabaseSessions();
        $browser = Browser::after($this, socialLogin(NativeProvider::Google)->assertRedirect(route('home')));

        // Setting a password needs a recent confirmation, at the provider for a password-less account.
        $redirect = $browser->get(route('social.redirect', ['provider' => 'google', 'confirm' => 1]))->assertRedirect();
        parse_str((string) parse_url((string) $redirect->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->socialNonce = $query['nonce'];
        $browser->get(route('social.callback', ['provider' => 'google', 'state' => $query['state'], 'code' => 'auth-code']))
            ->assertSessionHasNoErrors();

        $browser->send('PUT', route('user-password.update'), [
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertSessionHasNoErrors();
        expect(User::sole()->hasPassword())->toBeTrue();

        DB::table('sessions')->delete();
        $this->travel(30)->days();

        $browser->getJson(route('sync.pull'))->assertOk();
    });

    test('revoking the credentials of a password-less account also ends its remember cookie', function () {
        Browser::useDatabaseSessions();
        $browser = Browser::after($this, socialLogin(NativeProvider::Google)->assertRedirect(route('home')));

        $user = User::sole();
        app(RevokeCredentials::class)($user);
        $user->save();

        $browser->getJson(route('sync.pull'))->assertUnauthorized();
    });
});
