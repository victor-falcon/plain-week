<?php

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

test('users have a nullable lifetime_offer_seen_at cast to a date', function () {
    expect(Schema::hasColumn('users', 'lifetime_offer_seen_at'))->toBeTrue();

    $user = User::factory()->create();
    expect($user->refresh()->lifetime_offer_seen_at)->toBeNull();

    $user->forceFill(['lifetime_offer_seen_at' => '2026-12-01 10:00:00'])->save();
    expect($user->refresh()->lifetime_offer_seen_at)
        ->toBeInstanceOf(CarbonInterface::class)
        ->and($user->lifetime_offer_seen_at->toDateTimeString())->toBe('2026-12-01 10:00:00');
});
