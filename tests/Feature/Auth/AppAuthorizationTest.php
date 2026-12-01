<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A native app opens `/oauth/authorize` in a browser sheet. In SaaS mode a guest who signs up or logs in there has no
 * plan yet, and must still come back to the authorization (consent card, then the app's redirect with a code) instead
 * of the web paywall: free accounts use the App API.
 */

uses(RefreshDatabase::class);

const SHEET_CALLBACK = 'plainweek://oauth/callback';

beforeEach(function () {
    usePassportKeys();
    enableSaas();
});

/**
 * Registers a public app client and opens its authorization as a guest. Returns the authorize URL.
 */
function openAppAuthorization(?string $loginHint = null): string
{
    $clientId = test()->postJson('/oauth/register', [
        'client_name' => 'Plain Week for iOS',
        'redirect_uris' => [SHEET_CALLBACK],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'token_endpoint_auth_method' => 'none',
    ])->assertCreated()->json('client_id');

    $url = '/oauth/authorize?'.http_build_query(array_filter([
        'response_type' => 'code',
        'client_id' => $clientId,
        'redirect_uri' => SHEET_CALLBACK,
        'state' => 'app-state',
        'scope' => 'mcp:use',
        'code_challenge' => str_repeat('a', 43),
        'code_challenge_method' => 'S256',
        'login_hint' => $loginHint,
    ]));

    test()->get($url)->assertRedirect(route('login'));

    return $url;
}

/**
 * Follows a redirect to the consent card, approves it and returns the app's redirect.
 */
function approveOnConsentCard(TestResponse $response): string
{
    $location = (string) $response->assertRedirect()->headers->get('Location');
    expect(parse_url($location, PHP_URL_PATH))->toBe('/oauth/authorize');

    $authToken = null;
    test()->get($location)->assertOk()->assertInertia(function (Assert $page) use (&$authToken) {
        // The shared account summary stays intact: without its `hasAccess` the page would sync, get a 402 and
        // leave for the paywall.
        $page->component('oauth/authorize')->where('account.hasAccess', false);
        $authToken = $page->toArray()['props']['authToken'];
    });

    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    $clientId = $query['client_id'];

    return (string) test()->post('/oauth/authorize', [
        'state' => 'app-state',
        'client_id' => $clientId,
        'auth_token' => $authToken,
    ])->assertRedirect()->headers->get('Location');
}

function expectCodeForApp(string $location): void
{
    expect($location)->toStartWith(SHEET_CALLBACK.'?');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $callback);
    expect($callback['code'] ?? null)->toBeString()->not->toBeEmpty()
        ->and($callback['state'] ?? null)->toBe('app-state');
}

test('a new user who signs up during an app authorization gets back to the app with a code', function () {
    openAppAuthorization('ada@example.com');

    $this->get(route('register'))->assertInertia(fn (Assert $page) => $page->where('email', 'ada@example.com'));

    $response = $this->post(route('register.store'), [
        'name' => 'Ada',
        'email' => 'ada@example.com',
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    expect(User::firstWhere('email', 'ada@example.com')->hasAccess())->toBeFalse();
    expectCodeForApp(approveOnConsentCard($response));
});

test('an existing user without a plan who logs in during an app authorization gets back to the app', function () {
    $user = User::factory()->create(['email' => 'ada@example.com']);
    openAppAuthorization('ada@example.com');

    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('email', 'ada@example.com'));

    $response = $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);

    expectCodeForApp(approveOnConsentCard($response));
});

test('a user without a plan who passes the two-factor challenge gets back to the app', function () {
    $user = User::factory()->withTwoFactor()->create();
    openAppAuthorization();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));

    $response = $this->post(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1']);

    expectCodeForApp(approveOnConsentCard($response));
});

test('a signed-in user without a plan reaches the consent card again', function () {
    $url = openAppAuthorization();
    $this->actingAs(User::factory()->create());

    $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('oauth/authorize')
        ->where('account.hasAccess', false));
});

test('a user without a plan who verifies the email during an app authorization gets back to it', function () {
    $user = User::factory()->unverified()->create();
    openAppAuthorization();
    $this->actingAs($user);

    $verify = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
        'id' => $user->id,
        'hash' => sha1($user->email),
    ]);

    $location = (string) $this->get($verify)->assertRedirect()->headers->get('Location');

    expect(parse_url($location, PHP_URL_PATH))->toBe('/oauth/authorize')
        ->and($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

test('a user without a plan who opens the planner gets it, as a free account', function () {
    $this->actingAs(User::factory()->create())
        ->get('/')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('planner')->where('account.free.weeklyLimit', 5));
});

test('a user without a plan who denies the app goes back to it with access_denied', function () {
    $user = User::factory()->create();
    openAppAuthorization();

    $location = (string) $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect()->headers->get('Location');

    $authToken = null;
    $this->get($location)->assertOk()->assertInertia(function (Assert $page) use (&$authToken) {
        $authToken = $page->toArray()['props']['authToken'];
    });
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    $denied = (string) $this->delete('/oauth/authorize', [
        'state' => 'app-state',
        'client_id' => $query['client_id'],
        'auth_token' => $authToken,
    ])->assertRedirect()->headers->get('Location');

    expect($denied)->toStartWith(SHEET_CALLBACK.'?')->toContain('error=access_denied');
});
