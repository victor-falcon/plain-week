<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * `/oauth/authorize?...&login_hint=<email>` prefills the email on the login and sign-up pages a guest is sent to.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    usePassportKeys();
});

function authorizeAsGuest(?string $loginHint): void
{
    $clientId = test()->postJson('/oauth/register', [
        'client_name' => 'Plain Week for iOS',
        'redirect_uris' => ['plainweek://oauth/callback'],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'token_endpoint_auth_method' => 'none',
    ])->assertCreated()->json('client_id');

    test()->get('/oauth/authorize?'.http_build_query(array_filter([
        'response_type' => 'code',
        'client_id' => $clientId,
        'redirect_uri' => 'plainweek://oauth/callback',
        'state' => 'state',
        'scope' => 'mcp:use',
        'code_challenge' => str_repeat('a', 43),
        'code_challenge_method' => 'S256',
        'login_hint' => $loginHint,
    ])))->assertRedirect(route('login'));
}

test('the login and sign-up pages prefill the email the app suggested', function () {
    authorizeAsGuest('ada@example.com');

    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->component('auth/login')->where('email', 'ada@example.com'));
    $this->get(route('register'))->assertInertia(fn (Assert $page) => $page->component('auth/register')->where('email', 'ada@example.com'));
});

test('a hint that is not an email is ignored', function (?string $hint) {
    authorizeAsGuest($hint);

    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('email', null));
})->with([
    'missing' => [null],
    'not an email' => ['<script>alert(1)</script>'],
    'too long' => [str_repeat('a', 250).'@example.com'],
]);

test('without an OAuth authorization in progress there is nothing to prefill', function () {
    $this->withSession(['url.intended' => url('/settings/profile?login_hint=ada@example.com')])
        ->get(route('login'))
        ->assertInertia(fn (Assert $page) => $page->where('email', null));
});
