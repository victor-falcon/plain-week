<?php

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeStripe;

uses(RefreshDatabase::class);

afterEach(fn () => FakeStripe::uninstall());

test('users have a nullable lifetime_offer_seen_at cast to a date', function () {
    expect(Schema::hasColumn('users', 'lifetime_offer_seen_at'))->toBeTrue();

    $user = User::factory()->create();
    expect($user->refresh()->lifetime_offer_seen_at)->toBeNull();

    $user->forceFill(['lifetime_offer_seen_at' => '2026-12-01 10:00:00'])->save();
    expect($user->refresh()->lifetime_offer_seen_at)
        ->toBeInstanceOf(CarbonInterface::class)
        ->and($user->lifetime_offer_seen_at->toDateTimeString())->toBe('2026-12-01 10:00:00');
});

describe('POST /billing/lifetime-offer/seen', function () {
    test('marks the offer seen once and keeps the first time', function () {
        enableSaas();
        $this->travelTo('2026-12-01 10:00:00');
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->postJson(route('billing.lifetime-offer.seen'))->assertNoContent();
        expect($user->refresh()->lifetime_offer_seen_at->toDateTimeString())->toBe('2026-12-01 10:00:00');

        $this->travelTo('2026-12-05 10:00:00');
        $this->postJson(route('billing.lifetime-offer.seen'))->assertNoContent();
        expect($user->refresh()->lifetime_offer_seen_at->toDateTimeString())->toBe('2026-12-01 10:00:00');
    });

    test('only changes the signed-in account', function () {
        enableSaas();
        $other = User::factory()->create();
        $this->actingAs(User::factory()->create());

        $this->postJson(route('billing.lifetime-offer.seen'))->assertNoContent();

        expect($other->refresh()->lifetime_offer_seen_at)->toBeNull();
    });

    test('guests are refused', function () {
        enableSaas();

        $this->postJson(route('billing.lifetime-offer.seen'))->assertUnauthorized();
    });

    test('is a 404 on a self-hosted instance', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->postJson('/billing/lifetime-offer/seen')->assertNotFound();
        expect($user->refresh()->lifetime_offer_seen_at)->toBeNull();
    });
});

test('the plans page tells whether the offer was seen', function () {
    enableSaas();
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->get(route('billing.plans'))
        ->assertInertia(fn (Assert $page) => $page->where('lifetimeOfferSeen', false));

    $this->postJson(route('billing.lifetime-offer.seen'));
    // actingAs keeps this instance for every request; a real request reads the account again.
    $user->refresh();

    $this->get(route('billing.plans'))
        ->assertInertia(fn (Assert $page) => $page->where('lifetimeOfferSeen', true));
});
