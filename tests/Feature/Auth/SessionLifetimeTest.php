<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Browser;

/*
 * How long a browser stays signed in: a session lasts a week without a request and every request renews it; a
 * "remember me" cookie signs the browser in again after that. See also SocialLoginTest ("staying signed in").
 */

uses(RefreshDatabase::class);

function signInWithPassword(Browser $browser, User $user, bool $remember): void
{
    $browser->post(route('login.store'), ['email' => $user->email, 'password' => 'password', 'remember' => $remember ? 'on' : null])
        ->assertRedirect(route('home'));
}

test('the session lasts a week without a request', function () {
    expect(config('session.lifetime'))->toBe(7 * 24 * 60, 'SESSION_LIFETIME (in .env?) overrides the 7-day default');

    $this->freezeTime();
    $browser = new Browser($this);
    signInWithPassword($browser, User::factory()->create(), remember: false);

    expect($browser->sessionCookie()->getExpiresTime())->toBe(now()->addWeek()->getTimestamp());

    $this->travelTo(now()->addWeek()->subMinute());
    $browser->get(route('profile.edit'))->assertOk();
});

test('every request renews the session', function () {
    $browser = new Browser($this);
    signInWithPassword($browser, User::factory()->create(), remember: false);

    $lifetime = config()->integer('session.lifetime');

    // Three visits, each just before the session would expire: three lifetimes in all.
    for ($visit = 1; $visit <= 3; $visit++) {
        $this->travel($lifetime - 1)->minutes();
        $browser->get(route('profile.edit'))->assertOk();
        $browser->getJson(route('sync.pull'))->assertOk();
    }

    $this->travel($lifetime + 1)->minutes();
    $browser->get(route('profile.edit'))->assertRedirect(route('login'));
    $browser->getJson(route('sync.pull'))->assertUnauthorized();
});

test('"Remember me" keeps a password login signed in after the session', function () {
    $browser = new Browser($this);
    signInWithPassword($browser, User::factory()->create(), remember: true);

    DB::table('sessions')->delete();
    $this->travel(30)->days();

    $browser->get(route('profile.edit'))->assertOk();
});

test('an account without a password still cannot log in with one', function () {
    $user = User::factory()->create(['password' => null]);

    expect($user->getAuthPassword())->toBe('');

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertSessionHasErrors('email');
    $this->post(route('login.store'), ['email' => $user->email, 'password' => ''])
        ->assertSessionHasErrors('password');
    $this->assertGuest();
});

test('changing the password keeps "Remember me" working in this browser', function () {
    $browser = new Browser($this);
    signInWithPassword($browser, User::factory()->create(), remember: true);

    $browser->send('PUT', route('user-password.update'), [
        'current_password' => 'password',
        'password' => 'new-password-123',
        'password_confirmation' => 'new-password-123',
    ])->assertSessionHasNoErrors();

    DB::table('sessions')->delete();
    $this->travel(30)->days();

    $browser->get(route('profile.edit'))->assertOk();
});
