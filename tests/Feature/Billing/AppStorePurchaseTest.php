<?php

use App\Billing\Store;
use App\Billing\StorePurchaseState;
use App\Mail\WelcomeEmail;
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
    usePassportKeys();
    $this->stripe = enableSaas(monthly: true);
    $this->appStore = (new FakeAppStore)->install();
    Mail::fake();
});

afterEach(fn () => FakeStripe::uninstall());

/**
 * Sends signed transactions as the iOS app does, with the user's Bearer token.
 *
 * @param  string|list<string>  $signed
 */
function reportAppStorePurchase(User $user, string|array $signed): TestResponse
{
    app('auth')->forgetGuards();
    Passport::actingAs($user);

    $body = is_string($signed) ? ['signed_transaction' => $signed] : ['signed_transactions' => $signed];

    return test()->postJson(route('api.billing.app-store'), $body);
}

function appStorePurchase(): StorePurchase
{
    return StorePurchase::query()->where('store', Store::AppStore)->sole();
}

test('a monthly subscription bought in the App Store gives the plan', function () {
    $user = User::factory()->create();

    reportAppStorePurchase($user, $this->appStore->transaction())
        ->assertOk()
        ->assertJsonPath('purchases.0.productId', 'plainweek_monthly')
        ->assertJsonPath('purchases.0.state', 'active')
        ->assertJsonPath('account.hasAccess', true)
        ->assertJsonPath('account.plan', 'monthly')
        ->assertJsonPath('account.free', null);

    $purchase = appStorePurchase();
    expect($purchase->user_id)->toBe($user->id)
        ->and($purchase->purchase_token)->toBe('2000000000000001')
        ->and($purchase->order_id)->toBe('2000000000000001')
        ->and($purchase->environment)->toBe('Production')
        ->and($purchase->expires_at?->isFuture())->toBeTrue()
        ->and($user->refresh()->plan()?->value)->toBe('monthly');

    Mail::assertQueued(WelcomeEmail::class, 1);
});

test('a weekly subscription is the weekly plan', function () {
    reportAppStorePurchase(User::factory()->create(), $this->appStore->transaction(['productId' => 'plainweek_weekly']))
        ->assertOk()
        ->assertJsonPath('account.plan', 'weekly');
});

test('Sandbox purchases are accepted and recorded as such, unless turned off', function () {
    reportAppStorePurchase(User::factory()->create(), $this->appStore->transaction(['environment' => 'Sandbox']))->assertOk();
    expect(appStorePurchase()->environment)->toBe('Sandbox');

    config(['services.app_store.sandbox' => false]);

    reportAppStorePurchase(User::factory()->create(), $this->appStore->lifetime(['environment' => 'Sandbox']))
        ->assertStatus(422)
        ->assertJsonPath('reason', 'The payload is from an environment that is not accepted.');
});

test('a restore sends several transactions at once, and lifetime wins', function () {
    $user = User::factory()->create();

    reportAppStorePurchase($user, [$this->appStore->transaction(), $this->appStore->lifetime()])
        ->assertOk()
        ->assertJsonCount(2, 'purchases')
        ->assertJsonPath('account.plan', 'lifetime');
});

test('a restore skips transactions that do not verify, unless none does', function () {
    $user = User::factory()->create();
    $foreign = (new FakeAppStore)->transaction();

    reportAppStorePurchase($user, [$foreign, $this->appStore->lifetime()])
        ->assertOk()
        ->assertJsonCount(1, 'purchases')
        ->assertJsonPath('account.plan', 'lifetime');

    reportAppStorePurchase($user, [$foreign])
        ->assertStatus(422)
        ->assertJsonPath('code', 'invalid_transaction')
        ->assertJsonPath('errors.signed_transactions.0', 'The App Store transaction could not be verified.');
});

test('sending the same purchase again changes nothing', function () {
    $user = User::factory()->create();
    $transaction = $this->appStore->transaction();

    reportAppStorePurchase($user, $transaction)->assertOk();
    reportAppStorePurchase($user, $transaction)->assertOk();

    expect(StorePurchase::count())->toBe(1);
    Mail::assertQueued(WelcomeEmail::class, 1);
});

test('a Stripe subscription wins over an App Store one, and App Store lifetime over both', function () {
    $user = weeklySubscriber();

    reportAppStorePurchase($user, $this->appStore->transaction())->assertOk()->assertJsonPath('account.plan', 'weekly');
    reportAppStorePurchase($user, $this->appStore->lifetime())->assertOk()->assertJsonPath('account.plan', 'lifetime');
});

test('an App Store plan blocks a second subscription on the web, and lifetime blocks every checkout', function () {
    $user = User::factory()->create();
    reportAppStorePurchase($user, $this->appStore->transaction())->assertOk();
    $this->actingAs($user->refresh());

    $this->postJson(route('billing.checkout', 'weekly'))->assertStatus(409);
    $this->postJson(route('billing.checkout', 'monthly'))->assertStatus(409);

    reportAppStorePurchase($user, $this->appStore->lifetime())->assertOk();
    $this->actingAs($user->refresh());

    $this->postJson(route('billing.checkout', 'lifetime'))->assertStatus(409);
    expect($this->stripe->lastRequest('post', '/v1/checkout/sessions'))->toBeNull();
});

test('a purchase linked to another account is refused, all or none', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    reportAppStorePurchase($owner, $this->appStore->transaction())->assertOk();

    reportAppStorePurchase($other, [$this->appStore->lifetime(), $this->appStore->transaction()])
        ->assertStatus(409)
        ->assertJsonPath('code', 'purchase_owned_by_another_account');

    expect(StorePurchase::count())->toBe(1)
        ->and(appStorePurchase()->user_id)->toBe($owner->id)
        ->and($other->refresh()->hasAccess())->toBeFalse()
        ->and($owner->refresh()->plan()?->value)->toBe('monthly');
});

test('a restore skips old purchases linked to another account instead of failing', function () {
    $other = User::factory()->create();
    $expired = $this->appStore->transaction([
        'transactionId' => '9', 'originalTransactionId' => '9',
        'purchaseDate' => FakeAppStore::ms(now()->subMonths(3)),
        'expiresDate' => FakeAppStore::ms(now()->subMonths(2)),
    ]);
    reportAppStorePurchase($other, $expired)->assertOk()->assertJsonPath('purchases.0.state', 'expired');

    $user = User::factory()->create();
    reportAppStorePurchase($user, [$expired, $this->appStore->lifetime()])
        ->assertOk()
        ->assertJsonCount(1, 'purchases')
        ->assertJsonPath('account.plan', 'lifetime');

    expect(StorePurchase::where('purchase_token', '9')->sole()->user_id)->toBe($other->id);
});

test('a deleted account frees its purchases for the next account that restores them', function () {
    $user = User::factory()->create();
    reportAppStorePurchase($user, $this->appStore->transaction())->assertOk();

    $user->delete();

    reportAppStorePurchase(User::factory()->create(), $this->appStore->transaction())->assertOk();
});

test('an expired subscription gives no plan and leaves the account free', function () {
    $user = User::factory()->create();

    reportAppStorePurchase($user, $this->appStore->transaction([
        'purchaseDate' => FakeAppStore::ms(now()->subMonths(2)),
        'expiresDate' => FakeAppStore::ms(now()->subMonth()),
    ]))
        ->assertOk()
        ->assertJsonPath('purchases.0.state', 'expired')
        ->assertJsonPath('account.hasAccess', false)
        ->assertJsonPath('account.plan', null)
        ->assertJsonPath('account.free.weeklyLimit', 50);
});

test('a revoked purchase gives no plan, and an older copy does not bring it back', function (string $product, string $type) {
    $user = User::factory()->create();
    $ids = ['transactionId' => '5', 'originalTransactionId' => '5', 'productId' => $product, 'type' => $type, 'expiresDate' => $type === 'Non-Consumable' ? null : FakeAppStore::ms(now()->addMonth())];
    $stale = $this->appStore->transaction($ids);

    reportAppStorePurchase($user, $this->appStore->transaction([
        ...$ids,
        'revocationDate' => FakeAppStore::ms(now()),
        'revocationReason' => 0,
        'signedDate' => FakeAppStore::ms(now()->addMinute()),
    ]))->assertOk()->assertJsonPath('purchases.0.state', 'revoked')->assertJsonPath('account.hasAccess', false);

    reportAppStorePurchase($user, $stale)->assertOk()->assertJsonPath('account.hasAccess', false);

    expect(appStorePurchase()->state)->toBe(StorePurchaseState::Revoked);
})->with([
    'subscription' => ['plainweek_monthly', 'Auto-Renewable Subscription'],
    'lifetime' => ['plainweek_lifetime', 'Non-Consumable'],
]);

test('an invalid transaction is refused and nothing is stored', function (Closure $signed, string $reason) {
    $user = User::factory()->create();

    reportAppStorePurchase($user, $signed($this->appStore))
        ->assertStatus(422)
        ->assertJsonPath('code', 'invalid_transaction')
        ->assertJsonPath('reason', $reason);

    expect(StorePurchase::count())->toBe(0)->and($user->refresh()->hasAccess())->toBeFalse();
})->with([
    'another chain' => [fn (FakeAppStore $store) => (new FakeAppStore)->transaction(), 'The certificate chain does not end in the Apple root.'],
    'an intermediate from another chain' => [fn (FakeAppStore $store) => $store->sign(
        FakeAppStore::transactionPayload(),
        [$store->leaf, (new FakeAppStore)->intermediate, $store->root],
    ), 'The certificate chain does not verify.'],
    'only two certificates' => [fn (FakeAppStore $store) => $store->sign(FakeAppStore::transactionPayload(), [$store->leaf, $store->intermediate]), 'The JWS has no three-certificate chain.'],
    'a leaf without the App Store marker' => [fn (FakeAppStore $store) => tap(new FakeAppStore(['leafOid' => false]), fn ($s) => $s->install())->transaction(), 'The certificates are not App Store signing certificates.'],
    'an intermediate without the WWDR marker' => [fn (FakeAppStore $store) => tap(new FakeAppStore(['intermediateOid' => false]), fn ($s) => $s->install())->transaction(), 'The certificates are not App Store signing certificates.'],
    'an intermediate that is no CA' => [fn (FakeAppStore $store) => tap(new FakeAppStore(['intermediateIsCa' => false]), fn ($s) => $s->install())->transaction(), 'The certificates are not App Store signing certificates.'],
    'signed with another key' => [fn (FakeAppStore $store) => $store->sign(FakeAppStore::transactionPayload(), key: FakeAppStore::key()), 'The signature does not verify.'],
    'another algorithm' => [fn (FakeAppStore $store) => $store->sign(FakeAppStore::transactionPayload(), alg: 'RS256'), 'The JWS is not signed with ES256.'],
    'a tampered payload' => [fn (FakeAppStore $store) => (function () use ($store) {
        [$header, , $signature] = explode('.', $store->transaction());
        $payload = rtrim(strtr(base64_encode((string) json_encode(FakeAppStore::transactionPayload(['productId' => 'plainweek_lifetime', 'type' => 'Non-Consumable', 'signedDate' => FakeAppStore::ms(now())]))), '+/', '-_'), '=');

        return "{$header}.{$payload}.{$signature}";
    })(), 'The signature does not verify.'],
    'not a JWS' => [fn (FakeAppStore $store) => 'not-a-jws', 'Not a JWS.'],
    'another app' => [fn (FakeAppStore $store) => $store->transaction(['bundleId' => 'com.example.other']), 'The payload is for another app.'],
    'the Xcode environment' => [fn (FakeAppStore $store) => $store->transaction(['environment' => 'Xcode']), 'The payload is from an environment that is not accepted.'],
    'an unknown product' => [fn (FakeAppStore $store) => $store->transaction(['productId' => 'plainweek_yearly']), 'Unknown product [plainweek_yearly].'],
    'lifetime sold as a subscription' => [fn (FakeAppStore $store) => $store->transaction(['productId' => 'plainweek_lifetime']), 'The product [plainweek_lifetime] is not a Non-Consumable.'],
    'a subscription without expiry' => [fn (FakeAppStore $store) => $store->transaction(['expiresDate' => null]), 'The subscription transaction has no expiry.'],
    'signed in the future' => [fn (FakeAppStore $store) => $store->transaction(['signedDate' => FakeAppStore::ms(now()->addHour())]), 'The payload has no valid signing date.'],
    'signed before the certificate was valid' => [fn (FakeAppStore $store) => $store->transaction(['signedDate' => FakeAppStore::ms(now()->subDay())]), 'A certificate was not valid when the payload was signed.'],
]);

test('the bundled Apple root is trusted by default, so a test chain is refused', function () {
    config(['services.app_store.root_certificate' => resource_path('certificates/AppleRootCA-G3.cer')]);

    $root = openssl_x509_read("-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode((string) file_get_contents(resource_path('certificates/AppleRootCA-G3.cer'))), 64, "\n")."-----END CERTIFICATE-----\n");
    expect(openssl_x509_fingerprint($root, 'sha256'))->toBe('63343abfb89a6a03ebb57e9b3f5fa7be7c4f5c756f3017b3a8c488c3653e9179');

    reportAppStorePurchase(User::factory()->create(), $this->appStore->transaction())->assertStatus(422);
});

test('a missing Apple root is a server error, not a refused purchase', function () {
    config(['services.app_store.root_certificate' => '/nonexistent/root.cer']);
    $this->withoutExceptionHandling();

    expect(fn () => reportAppStorePurchase(User::factory()->create(), $this->appStore->transaction()))
        ->toThrow(RuntimeException::class, 'could not be read');
});

test('the body needs one or more signed transactions', function (array $body) {
    Passport::actingAs(User::factory()->create());

    $this->postJson(route('api.billing.app-store'), $body)->assertStatus(422);
})->with([
    'nothing' => [[]],
    'an empty list' => [['signed_transactions' => []]],
    'not strings' => [['signed_transactions' => [['a' => 1]]]],
    'both forms' => [['signed_transaction' => 'a', 'signed_transactions' => ['b']]],
]);

test('the endpoint needs a token, and does not exist outside SaaS mode', function () {
    $this->postJson(route('api.billing.app-store'), ['signed_transaction' => 'x'])->assertUnauthorized();

    config(['saas.enabled' => false]);
    Passport::actingAs(User::factory()->create());

    $this->postJson(route('api.billing.app-store'), ['signed_transaction' => $this->appStore->transaction()])->assertNotFound();
});
