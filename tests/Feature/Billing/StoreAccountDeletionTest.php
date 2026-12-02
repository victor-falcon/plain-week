<?php

use App\Actions\Account\DeleteAccount;
use App\Billing\Store;
use App\Billing\StorePurchaseState;
use App\Models\StorePurchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeStripe;

uses(RefreshDatabase::class);

beforeEach(function () {
    enableSaas(monthly: true);
    $this->play = useGooglePlay();
    $this->user = User::factory()->create();
});

afterEach(fn () => FakeStripe::uninstall());

function storePurchase(User $user, Store $store, string $token, StorePurchaseState $state = StorePurchaseState::Active, string $productId = 'plainweek_monthly'): StorePurchase
{
    $purchase = new StorePurchase([
        'store' => $store,
        'product_id' => $productId,
        'purchase_token' => $token,
        'state' => $state,
        'expires_at' => $productId === 'plainweek_lifetime' ? null : now()->addMonth(),
    ]);
    $purchase->user_id = $user->id;
    $purchase->save();

    return $purchase;
}

function deleteInSettings(User $user): TestResponse
{
    return test()->actingAs($user)->delete(route('profile.destroy'), ['password' => 'password']);
}

test('an active Google Play subscription stops renewing before the account is deleted', function (StorePurchaseState $state, string $googleState) {
    $this->play->subscribe('tok', overrides: ['subscriptionState' => $googleState]);
    storePurchase($this->user, Store::GooglePlay, 'tok', $state);

    deleteInSettings($this->user)->assertRedirect('/');

    expect($this->play->cancelled)->toBe(['tok'])
        ->and($this->user->fresh())->toBeNull()
        ->and(StorePurchase::count())->toBe(0);
})->with([
    'active' => [StorePurchaseState::Active, 'SUBSCRIPTION_STATE_ACTIVE'],
    'grace period' => [StorePurchaseState::GracePeriod, 'SUBSCRIPTION_STATE_IN_GRACE_PERIOD'],
    'on hold' => [StorePurchaseState::OnHold, 'SUBSCRIPTION_STATE_ON_HOLD'],
]);

test('a Play subscription that no longer renews is not cancelled again', function () {
    $this->play->subscribe('canceled', overrides: ['subscriptionState' => 'SUBSCRIPTION_STATE_CANCELED']);
    storePurchase($this->user, Store::GooglePlay, 'canceled', StorePurchaseState::Canceled);
    storePurchase($this->user, Store::GooglePlay, 'expired', StorePurchaseState::Expired);
    storePurchase($this->user, Store::GooglePlay, 'replaced', StorePurchaseState::Replaced);

    deleteInSettings($this->user)->assertRedirect('/');

    expect($this->play->cancelled)->toBe([])
        ->and($this->user->fresh())->toBeNull();
});

test('a stored state that lags behind Google is checked first: one Google says is cancelled is left alone', function () {
    $this->play->subscribe('tok', overrides: ['subscriptionState' => 'SUBSCRIPTION_STATE_CANCELED']);
    storePurchase($this->user, Store::GooglePlay, 'tok');

    deleteInSettings($this->user)->assertRedirect('/');

    expect($this->play->cancelled)->toBe([])
        ->and($this->user->fresh())->toBeNull();
});

test('when Google Play cannot be reached the account is kept and can be deleted later', function () {
    $this->play->subscribe('tok');
    storePurchase($this->user, Store::GooglePlay, 'tok');
    $this->play->down = true;

    deleteInSettings($this->user)
        ->assertRedirect(route('profile.edit'))
        ->assertInertiaFlash('toast.type', 'error');

    expect($this->user->fresh())->not->toBeNull()
        ->and(StorePurchase::count())->toBe(1);

    $this->play->down = false;
    deleteInSettings($this->user)->assertRedirect('/');

    expect($this->play->cancelled)->toBe(['tok'])
        ->and($this->user->fresh())->toBeNull();
});

test('a refused cancel blocks the deletion only while Google still says the subscription renews', function () {
    $this->play->subscribe('tok');
    storePurchase($this->user, Store::GooglePlay, 'tok');
    $this->play->cancelFails = true;

    deleteInSettings($this->user)->assertRedirect(route('profile.edit'));
    expect($this->user->fresh())->not->toBeNull();

    // The user cancelled it in Google Play meanwhile: the cancel is refused, but nothing renews any more.
    $this->play->stateWhenCancelFails = 'SUBSCRIPTION_STATE_CANCELED';
    $this->play->subscriptions['tok']['subscriptionState'] = 'SUBSCRIPTION_STATE_ACTIVE';

    deleteInSettings($this->user)->assertRedirect('/');
    expect($this->user->fresh())->toBeNull();
});

test('a subscription Google no longer knows counts as cancelled', function () {
    Exceptions::fake();
    storePurchase($this->user, Store::GooglePlay, 'forgotten');

    deleteInSettings($this->user)->assertRedirect('/');

    expect($this->play->cancelled)->toBe([])
        ->and($this->user->fresh())->toBeNull();
    // Still paid for: Google forgetting it may be a misconfiguration, so it is reported.
    Exceptions::assertReportedCount(1);
});

test('without a Play service account the account is still deleted, and that is reported', function () {
    Exceptions::fake();
    config(['services.google_play.service_account_json' => null, 'services.google_play.service_account_path' => null]);
    storePurchase($this->user, Store::GooglePlay, 'tok');

    deleteInSettings($this->user)->assertRedirect('/');

    expect($this->play->cancelled)->toBe([])
        ->and($this->user->fresh())->toBeNull();
    Exceptions::assertReportedCount(1);
});

test('lifetime purchases and App Store subscriptions are not sent to Google Play', function () {
    storePurchase($this->user, Store::GooglePlay, 'lifetime', productId: 'plainweek_lifetime');
    storePurchase($this->user, Store::AppStore, '2000000123456789');
    $this->play->down = true;

    deleteInSettings($this->user)->assertRedirect('/');

    expect($this->play->cancelled)->toBe([])
        ->and($this->user->fresh())->toBeNull();
});

test('the profile page tells the delete dialog which store subscriptions still renew', function () {
    storePurchase($this->user, Store::AppStore, '2000000123456789');
    storePurchase($this->user, Store::GooglePlay, 'canceled', StorePurchaseState::Canceled);

    $this->actingAs($this->user)->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('storeSubscriptions', ['googlePlay' => false, 'appStore' => true]));

    storePurchase($this->user, Store::GooglePlay, 'active');

    expect(DeleteAccount::renewingStoreSubscriptions($this->user))->toBe(['googlePlay' => true, 'appStore' => true]);
});

test('without a Play service account the dialog does not promise to cancel the Play subscription', function () {
    config(['services.google_play.service_account_json' => null, 'services.google_play.service_account_path' => null]);
    storePurchase($this->user, Store::GooglePlay, 'active');

    $this->actingAs($this->user)->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('storeSubscriptions', ['googlePlay' => false, 'appStore' => false]));
});

test('without store purchases the dialog warns about none', function () {
    storePurchase($this->user, Store::AppStore, 'lifetime', productId: 'plainweek_lifetime');

    $this->actingAs($this->user)->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('storeSubscriptions', ['googlePlay' => false, 'appStore' => false]));
});
