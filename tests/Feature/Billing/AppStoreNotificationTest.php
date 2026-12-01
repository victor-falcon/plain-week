<?php

use App\Billing\Store;
use App\Billing\StorePurchaseState;
use App\Models\StorePurchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Tests\Support\FakeAppStore;
use Tests\Support\FakeStripe;

uses(RefreshDatabase::class);

beforeEach(function () {
    enableSaas(monthly: true);
    $this->appStore = (new FakeAppStore)->install();
    Mail::fake();
});

afterEach(fn () => FakeStripe::uninstall());

/**
 * Posts a notification the way Apple does: `{ signedPayload }`, no auth.
 */
function notifyAppStore(string $signedPayload): TestResponse
{
    return test()->postJson('/webhooks/app-store', ['signedPayload' => $signedPayload]);
}

/**
 * A monthly subscription (original transaction 2000000000000001) linked to a new account.
 *
 * @param  array<string, mixed>  $overrides
 */
function appStoreSubscriber(array $overrides = []): User
{
    $user = User::factory()->create();

    (new StorePurchase)->forceFill([
        'user_id' => $user->id,
        'store' => Store::AppStore,
        'purchase_token' => '2000000000000001',
        'order_id' => '2000000000000001',
        'product_id' => 'plainweek_monthly',
        'state' => StorePurchaseState::Active,
        'environment' => 'Production',
        'purchased_at' => now()->subMonth(),
        'expires_at' => now()->addMinute(),
        'signed_date' => FakeAppStore::ms(now()->subMonth()),
        ...$overrides,
    ])->save();

    return $user;
}

function storedAppStorePurchase(): StorePurchase
{
    return StorePurchase::query()->where('store', Store::AppStore)->sole();
}

test('a renewal extends the subscription', function () {
    $user = appStoreSubscriber();
    $expires = now()->addMonth()->startOfSecond();

    notifyAppStore($this->appStore->notification('DID_RENEW', transaction: [
        'transactionId' => '2000000000000002',
        'purchaseDate' => FakeAppStore::ms(now()),
        'expiresDate' => FakeAppStore::ms($expires),
    ]))->assertNoContent();

    $purchase = storedAppStorePurchase();
    expect($purchase->order_id)->toBe('2000000000000002')
        ->and($purchase->expires_at?->timestamp)->toBe($expires->timestamp);

    $this->travel(2)->days();
    expect($user->refresh()->plan()?->value)->toBe('monthly');
});

test('an upgrade to another product of the group changes the plan', function () {
    $user = appStoreSubscriber(['product_id' => 'plainweek_weekly']);

    notifyAppStore($this->appStore->notification('DID_CHANGE_RENEWAL_PREF', 'UPGRADE', [
        'transactionId' => '2000000000000002',
        'productId' => 'plainweek_monthly',
        'purchaseDate' => FakeAppStore::ms(now()),
    ]))->assertNoContent();

    expect($user->refresh()->plan()?->value)->toBe('monthly');
});

test('turning auto-renew off keeps access until the expiry', function () {
    $user = appStoreSubscriber(['expires_at' => now()->addMonth()]);

    notifyAppStore($this->appStore->notification('DID_CHANGE_RENEWAL_STATUS', 'AUTO_RENEW_DISABLED', [
        'purchaseDate' => FakeAppStore::ms(now()->subMonth()),
        'expiresDate' => FakeAppStore::ms(now()->addMonth()),
    ], ['autoRenewStatus' => 0]))->assertNoContent();

    expect(storedAppStorePurchase()->state)->toBe(StorePurchaseState::Canceled)
        ->and($user->refresh()->hasAccess())->toBeTrue();

    // The app's copy of the same transaction, signed later, carries no renewal info: it stays canceled.
    usePassportKeys();
    Passport::actingAs($user);
    $this->postJson(route('api.billing.app-store'), ['signed_transaction' => $this->appStore->transaction([
        'purchaseDate' => FakeAppStore::ms(now()->subMonth()),
        'expiresDate' => FakeAppStore::ms(now()->addMonth()),
        'signedDate' => FakeAppStore::ms(now()->addSecond()),
    ])])->assertOk()->assertJsonPath('purchases.0.state', 'canceled');
});

test('an expired subscription stops giving access', function () {
    $user = appStoreSubscriber();

    notifyAppStore($this->appStore->notification('EXPIRED', 'VOLUNTARY', [
        'purchaseDate' => FakeAppStore::ms(now()->subMonth()),
        'expiresDate' => FakeAppStore::ms(now()->subSecond()),
    ]))->assertNoContent();

    expect(storedAppStorePurchase()->state)->toBe(StorePurchaseState::Expired)
        ->and($user->refresh()->hasAccess())->toBeFalse();
});

test('the billing grace period keeps access until Apple says it expired', function () {
    $user = appStoreSubscriber(['expires_at' => now()->subHour()]);
    expect($user->hasAccess())->toBeFalse();
    $transaction = ['purchaseDate' => FakeAppStore::ms(now()->subMonth()), 'expiresDate' => FakeAppStore::ms(now()->subHour())];

    notifyAppStore($this->appStore->notification('DID_FAIL_TO_RENEW', 'GRACE_PERIOD', $transaction, [
        'gracePeriodExpiresDate' => FakeAppStore::ms(now()->addDays(6)),
    ]))->assertNoContent();

    expect(storedAppStorePurchase()->state)->toBe(StorePurchaseState::GracePeriod)
        ->and($user->refresh()->hasAccess())->toBeTrue();

    // The app's copy of the same transaction carries no renewal info: it does not end the grace period.
    Passport::actingAs($user);
    usePassportKeys();
    $this->postJson(route('api.billing.app-store'), ['signed_transaction' => $this->appStore->transaction([
        ...$transaction, 'signedDate' => FakeAppStore::ms(now()->addSecond()),
    ])])->assertOk()->assertJsonPath('account.hasAccess', true);

    notifyAppStore($this->appStore->notification('EXPIRED', 'BILLING_RETRY', [
        ...$transaction, 'signedDate' => FakeAppStore::ms(now()->addMinute()),
    ]))->assertNoContent();

    expect($user->refresh()->hasAccess())->toBeFalse();
});

test('a refund revokes the subscription and a reversed refund restores it', function () {
    $user = appStoreSubscriber(['expires_at' => now()->addMonth()]);
    $transaction = ['purchaseDate' => FakeAppStore::ms(now()->subMonth()), 'expiresDate' => FakeAppStore::ms(now()->addMonth())];

    notifyAppStore($this->appStore->notification('REFUND', transaction: [
        ...$transaction,
        'revocationDate' => FakeAppStore::ms(now()),
        'revocationReason' => 1,
    ]))->assertNoContent();

    expect(storedAppStorePurchase()->state)->toBe(StorePurchaseState::Revoked)
        ->and($user->refresh()->hasAccess())->toBeFalse();

    notifyAppStore($this->appStore->notification('REFUND_REVERSED', transaction: [
        ...$transaction,
        'signedDate' => FakeAppStore::ms(now()->addMinute()),
    ]))->assertNoContent();

    expect(storedAppStorePurchase()->state)->toBe(StorePurchaseState::Active)
        ->and($user->refresh()->hasAccess())->toBeTrue();
});

test('a revoked lifetime purchase stops giving access', function () {
    $user = appStoreSubscriber([
        'purchase_token' => '3000000000000001', 'order_id' => '3000000000000001',
        'product_id' => 'plainweek_lifetime', 'expires_at' => null,
    ]);
    expect($user->plan()?->value)->toBe('lifetime');

    notifyAppStore($this->appStore->notification('REVOKE', transaction: [
        'transactionId' => '3000000000000001',
        'originalTransactionId' => '3000000000000001',
        'productId' => 'plainweek_lifetime',
        'type' => 'Non-Consumable',
        'expiresDate' => null,
        'purchaseDate' => FakeAppStore::ms(now()->subMonth()),
        'revocationDate' => FakeAppStore::ms(now()),
        'revocationReason' => 0,
    ]))->assertNoContent();

    expect($user->refresh()->hasAccess())->toBeFalse();
});

test('a notification older than the stored state changes nothing', function () {
    $user = appStoreSubscriber([
        'order_id' => '2000000000000002',
        'purchased_at' => now(),
        'expires_at' => now()->addMonth(),
        'signed_date' => FakeAppStore::ms(now()),
    ]);

    // The previous period's expiry, delivered late.
    notifyAppStore($this->appStore->notification('EXPIRED', transaction: [
        'transactionId' => '2000000000000001',
        'purchaseDate' => FakeAppStore::ms(now()->subMonth()),
        'expiresDate' => FakeAppStore::ms(now()->subSecond()),
    ]))->assertNoContent();

    expect(storedAppStorePurchase()->order_id)->toBe('2000000000000002')
        ->and($user->refresh()->hasAccess())->toBeTrue();
});

test('a notification about a purchase no account has claimed is kept for when one does', function () {
    notifyAppStore($this->appStore->notification('SUBSCRIBED', 'INITIAL_BUY'))->assertNoContent();

    expect(storedAppStorePurchase()->user_id)->toBeNull();
});

test('a refund that came before the claim is not undone by an older copy of the transaction', function () {
    $lifetime = [
        'transactionId' => '3000000000000001', 'originalTransactionId' => '3000000000000001',
        'productId' => 'plainweek_lifetime', 'type' => 'Non-Consumable', 'expiresDate' => null,
    ];
    $kept = $this->appStore->transaction($lifetime);

    notifyAppStore($this->appStore->notification('REFUND', transaction: [
        ...$lifetime,
        'revocationDate' => FakeAppStore::ms(now()),
        'revocationReason' => 0,
        'signedDate' => FakeAppStore::ms(now()->addMinute()),
    ]))->assertNoContent();

    usePassportKeys();
    $user = User::factory()->create();
    Passport::actingAs($user);
    $this->postJson(route('api.billing.app-store'), ['signed_transaction' => $kept])
        ->assertOk()
        ->assertJsonPath('account.hasAccess', false);

    expect(storedAppStorePurchase()->user_id)->toBe($user->id);
});

test('Apple\'s test notification is acknowledged', function () {
    notifyAppStore($this->appStore->sign([
        'notificationType' => 'TEST',
        'notificationUUID' => 'b3f6b3a2-0000-4000-8000-000000000002',
        'data' => ['bundleId' => 'es.victorfalcon.plainweek', 'environment' => 'Sandbox'],
    ]))->assertNoContent();

    expect(StorePurchase::count())->toBe(0);
});

test('a notification that does not verify is refused', function (Closure $payload) {
    $user = appStoreSubscriber();

    notifyAppStore($payload($this->appStore))->assertStatus(400);

    expect($user->refresh()->hasAccess())->toBeTrue();
})->with([
    'another chain' => fn (FakeAppStore $store) => (new FakeAppStore)->notification('REFUND', transaction: ['revocationDate' => FakeAppStore::ms(now())]),
    'another app' => fn (FakeAppStore $store) => $store->sign([
        'notificationType' => 'REFUND',
        'data' => ['bundleId' => 'com.example.other', 'environment' => 'Production', 'signedTransactionInfo' => $store->transaction(['revocationDate' => FakeAppStore::ms(now())])],
    ]),
    'a transaction from another chain' => fn (FakeAppStore $store) => $store->sign([
        'notificationType' => 'REFUND',
        'data' => ['bundleId' => 'es.victorfalcon.plainweek', 'environment' => 'Production', 'signedTransactionInfo' => (new FakeAppStore)->transaction(['revocationDate' => FakeAppStore::ms(now())])],
    ]),
    'garbage' => fn (FakeAppStore $store) => 'garbage',
]);

test('a request without a signed payload is refused', function () {
    $this->postJson('/webhooks/app-store', [])->assertStatus(400);
});

test('the webhook does not exist outside SaaS mode', function () {
    config(['saas.enabled' => false]);

    notifyAppStore($this->appStore->notification('DID_RENEW'))->assertNotFound();
});
