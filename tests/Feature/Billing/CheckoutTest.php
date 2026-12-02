<?php

use App\Billing\Plan;
use App\Billing\Store;
use App\Billing\StorePurchaseState;
use App\Models\StorePurchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\InvalidRequestException;
use Tests\Support\FakeStripe;

uses(RefreshDatabase::class);

const APP_STORE_SUBSCRIPTIONS = 'https://apps.apple.com/account/subscriptions';

const PLAY_MONTHLY_SUBSCRIPTION = 'https://play.google.com/store/account/subscriptions?sku=plainweek_monthly&package=com.example.plainweek';

beforeEach(function () {
    $this->stripe = enableSaas();
});

afterEach(fn () => FakeStripe::uninstall());

test('weekly checkout starts a tax-calculated subscription that requires accepting the terms', function () {
    $user = User::factory()->create(['email' => 'ana@example.com']);
    $this->actingAs($user);

    $this->post(route('billing.checkout', 'weekly'))
        ->assertRedirect('https://checkout.stripe.com/c/pay/cs_test');

    expect($this->stripe->lastRequest('post', '/v1/customers'))->toMatchArray(['email' => 'ana@example.com'])
        ->and($user->refresh()->stripe_id)->toBe('cus_test');

    $session = $this->stripe->lastRequest('post', '/v1/checkout/sessions');

    expect($session)
        ->toMatchArray([
            'mode' => 'subscription',
            'customer' => 'cus_test',
            'client_reference_id' => (string) $user->id,
            'success_url' => route('billing.success').'?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => route('billing.plans'),
            'automatic_tax' => ['enabled' => true],
            'tax_id_collection' => ['enabled' => true],
            'consent_collection' => ['terms_of_service' => 'required'],
            'metadata' => ['plan' => 'weekly'],
            // The fake sees the form encoding: booleans are strings.
            'managed_payments' => ['enabled' => 'false'],
            'customer_update' => ['address' => 'auto', 'name' => 'auto'],
        ])
        ->and($session['line_items'])->toBe([['price' => 'price_weekly', 'quantity' => 1]])
        ->and($session)->not->toHaveKey('discounts')
        ->and($session['custom_text']['terms_of_service_acceptance']['message'])
        ->toContain('14-day right of withdrawal')
        ->toContain(route('legal.terms'));
});

test('lifetime checkout is a one-time payment with the launch coupon and an invoice', function () {
    $this->actingAs(User::factory()->create());

    $this->post(route('billing.checkout', 'lifetime'))->assertRedirect('https://checkout.stripe.com/c/pay/cs_test');

    $session = $this->stripe->lastRequest('post', '/v1/checkout/sessions');

    expect($session)->toMatchArray([
        'mode' => 'payment',
        'line_items' => [['price' => 'price_lifetime', 'quantity' => 1]],
        'discounts' => [['coupon' => 'LAUNCH75']],
        'invoice_creation' => ['enabled' => true, 'invoice_data' => ['metadata' => ['is_on_session_checkout' => true]]],
        'automatic_tax' => ['enabled' => true],
        'consent_collection' => ['terms_of_service' => 'required'],
        'metadata' => ['plan' => 'lifetime'],
    ]);
});

test('lifetime checkout has no discount without a launch coupon', function () {
    config(['saas.launch_coupon' => null]);
    $this->actingAs(User::factory()->create());

    $this->post(route('billing.checkout', 'lifetime'))->assertRedirect();

    expect($this->stripe->lastRequest('post', '/v1/checkout/sessions'))->not->toHaveKey('discounts');
});

test('an Inertia visit gets an external redirect and a plain fetch gets the URL', function () {
    $this->actingAs(User::factory()->create());

    $this->post(route('billing.checkout', 'weekly'), [], ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'https://checkout.stripe.com/c/pay/cs_test');

    $this->postJson(route('billing.checkout', 'weekly'))
        ->assertOk()
        ->assertExactJson(['url' => 'https://checkout.stripe.com/c/pay/cs_test']);
});

test('a weekly subscriber can upgrade to lifetime but not subscribe again', function () {
    $this->actingAs(weeklySubscriber());

    $this->post(route('billing.checkout', 'weekly'))->assertRedirect(route('billing.edit'));
    $this->postJson(route('billing.checkout', 'weekly'))->assertStatus(409);
    $this->post(route('billing.checkout', 'lifetime'))->assertRedirect('https://checkout.stripe.com/c/pay/cs_test');
});

test('an unpaid weekly subscription is fixed in the portal, not doubled', function (string $status) {
    $this->actingAs(weeklySubscriber($status));
    $this->stripe->on('get', '/v1/subscription_items/si_test', ['id' => 'si_test', 'object' => 'subscription_item', 'current_period_end' => now()->timestamp]);

    $this->post(route('billing.checkout', 'weekly'))->assertRedirect(route('billing.edit'));
    expect($this->stripe->lastRequest('post', '/v1/checkout/sessions'))->toBeNull();

    $this->get(route('billing.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('plan', null)
        ->where('subscription.paymentFailed', true)
        ->where('hasStripeCustomer', true));
})->with(['past_due', 'incomplete']);

test('a missing launch coupon shows and charges the regular price', function () {
    config(['saas.launch_coupon' => 'GONE']);
    $this->stripe->on('get', '/v1/coupons/GONE', fn () => throw new InvalidRequestException('No such coupon'));
    $this->actingAs(User::factory()->create());

    $this->getJson(route('billing.plans'))->assertOk()->assertJsonPath('plans.lifetime.price', '€64');
    $this->post(route('billing.checkout', 'lifetime'))->assertRedirect();
    expect($this->stripe->lastRequest('post', '/v1/checkout/sessions'))->not->toHaveKey('discounts');
});

test('an unknown checkout session id waits on the paywall instead of failing', function () {
    $this->actingAs(User::factory()->create(['stripe_id' => 'cus_test']));
    $this->stripe->on('get', '/v1/checkout/sessions/cs_bogus', fn () => throw new InvalidRequestException('No such checkout.session'));

    $this->get(route('billing.success', ['session_id' => 'cs_bogus']))
        ->assertRedirect(route('billing.plans', ['processing' => 1]));
});

test('a lifetime account cannot buy again', function (string $plan) {
    $this->actingAs(User::factory()->create(['lifetime_purchased_at' => now()]));

    $this->post(route('billing.checkout', $plan))->assertRedirect(route('billing.edit'));
    expect($this->stripe->requests)->toBeEmpty();
})->with(['weekly', 'lifetime']);

test('an unknown plan is a 404', function () {
    $this->actingAs(User::factory()->create());

    $this->post('/billing/checkout/yearly')->assertNotFound();
});

test('Monthly is not sold until its price exists in Stripe', function () {
    $this->actingAs(User::factory()->create());

    $this->getJson(route('billing.plans'))->assertOk()->assertJsonPath('plans.monthly', null);
    $this->getJson(route('billing.prices'))->assertOk()->assertJsonPath('plans.monthly', null);
    $this->post(route('billing.checkout', 'monthly'))->assertNotFound();
    $this->postJson(route('billing.promotion-code', 'monthly'), ['code' => 'ANY'])->assertNotFound();
    expect($this->stripe->lastRequest('post', '/v1/checkout/sessions'))->toBeNull();

    // The missing price is cached like a found one: Stripe is asked once, not on every visit.
    $lookups = fn () => collect($this->stripe->requests)
        ->filter(fn (array $request) => $request['path'] === '/v1/prices' && $request['params']['lookup_keys'] === ['plainweek_monthly'])
        ->count();
    expect($lookups())->toBe(1);
});

test('monthly checkout starts a subscription on the monthly price', function () {
    $this->stripe = enableSaas(monthly: true);
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->getJson(route('billing.prices'))->assertOk()->assertJsonPath('plans.monthly', ['price' => '€7.99']);
    $this->post(route('billing.checkout', 'monthly'))->assertRedirect('https://checkout.stripe.com/c/pay/cs_test');

    $session = $this->stripe->lastRequest('post', '/v1/checkout/sessions');

    expect($session)
        ->toMatchArray(['mode' => 'subscription', 'metadata' => ['plan' => 'monthly'], 'automatic_tax' => ['enabled' => true]])
        ->and($session['line_items'])->toBe([['price' => 'price_monthly', 'quantity' => 1]]);
});

test('a monthly subscriber has the monthly plan, can upgrade to lifetime but not subscribe again', function () {
    $this->stripe = enableSaas(monthly: true);
    $user = monthlySubscriber();
    $this->actingAs($user);
    $this->stripe->on('get', '/v1/subscription_items/si_test', [
        'id' => 'si_test', 'object' => 'subscription_item', 'current_period_end' => now()->addMonth()->timestamp,
    ]);

    expect($user->plan()?->value)->toBe('monthly')
        ->and($user->hasAccess())->toBeTrue()
        ->and($user->accountSummary())->toBe(['hasAccess' => true, 'plan' => 'monthly', 'free' => null]);

    $this->get(route('billing.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('plan', 'monthly')
        ->where('subscription.cancelled', false)
        ->where('lifetimeOffer.price', '€16'));

    // Weekly and Monthly are the same subscription: switching between them is done in the portal.
    $this->postJson(route('billing.checkout', 'monthly'))->assertStatus(409);
    $this->postJson(route('billing.checkout', 'weekly'))->assertStatus(409);
    $this->post(route('billing.checkout', 'lifetime'))->assertRedirect('https://checkout.stripe.com/c/pay/cs_test');
});

test('a weekly subscriber stays weekly once Monthly exists', function () {
    enableSaas(monthly: true);

    expect(weeklySubscriber()->plan()?->value)->toBe('weekly');
});

test('a subscriber on a monthly price that is no longer the current one is still monthly', function () {
    // The monthly price was replaced: the lookup key moved to a new price and the old one was archived.
    $this->stripe->on('get', '/v1/prices/price_monthly_2025', ['id' => 'price_monthly_2025', 'object' => 'price', 'recurring' => ['interval' => 'month']]);
    $user = monthlySubscriber();
    $user->subscription('default')->forceFill(['stripe_price' => 'price_monthly_2025'])->save();

    expect($user->plan()?->value)->toBe('monthly');

    // The interval of a price never changes: it is asked once.
    $user->plan();
    expect(collect($this->stripe->requests)->where('path', '/v1/prices/price_monthly_2025'))->toHaveCount(1);
});

test('while Stripe cannot be reached a subscriber keeps access, shown as weekly', function () {
    $this->stripe->on('get', '/v1/prices/price_monthly', fn () => throw new ApiConnectionException('Could not connect to Stripe'));
    $user = monthlySubscriber();

    expect($user->hasAccess())->toBeTrue()
        ->and($user->plan()?->value)->toBe('weekly')
        ->and($user->plan()?->value)->toBe('weekly');

    // After a failure it waits a minute before asking again.
    expect($this->stripe->requests)->toHaveCount(1);
});

test('a guest who picks a plan logs in first and comes back to it', function () {
    $this->get(route('billing.checkout', 'lifetime'))->assertRedirect(route('login'));

    expect(session('url.intended'))->toBe(route('billing.checkout', 'lifetime'));
});

test('a paid lifetime checkout grants access on return, before the webhook', function () {
    $user = User::factory()->create(['stripe_id' => 'cus_test']);
    $this->actingAs($user);
    $this->stripe->on('get', '/v1/checkout/sessions/cs_paid', [
        'id' => 'cs_paid', 'object' => 'checkout.session', 'customer' => 'cus_test', 'mode' => 'payment',
        'status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_paid',
        'metadata' => ['plan' => 'lifetime'], 'subscription' => null,
    ]);

    $this->get(route('billing.success', ['session_id' => 'cs_paid']))
        ->assertRedirect(route('home'))
        ->assertInertiaFlash('celebration', ['plan' => 'lifetime']);

    expect($user->refresh())
        ->hasLifetime()->toBeTrue()
        ->lifetime_payment_id->toBe('pi_paid');
});

test('a completed weekly checkout stores the subscription on return', function () {
    $user = User::factory()->create(['stripe_id' => 'cus_test']);
    $this->actingAs($user);
    $this->stripe->on('get', '/v1/checkout/sessions/cs_weekly', [
        'id' => 'cs_weekly', 'object' => 'checkout.session', 'customer' => 'cus_test', 'mode' => 'subscription',
        'status' => 'complete', 'payment_status' => 'paid', 'metadata' => ['plan' => 'weekly'],
        'subscription' => stripeSubscription(),
    ]);

    $this->get(route('billing.success', ['session_id' => 'cs_weekly']))
        ->assertRedirect(route('home'))
        ->assertInertiaFlash('celebration', ['plan' => 'weekly']);

    expect($user->refresh()->plan()?->value)->toBe('weekly');
    push([wireTask()])->assertOk();
});

test('an unconfirmed or foreign checkout session waits on the paywall', function (array $session) {
    $user = User::factory()->create(['stripe_id' => 'cus_test']);
    $this->actingAs($user);
    $this->stripe->on('get', '/v1/checkout/sessions/cs_other', [
        'id' => 'cs_other', 'object' => 'checkout.session', 'mode' => 'payment', 'payment_intent' => 'pi_other',
        'metadata' => ['plan' => 'lifetime'], 'subscription' => null, ...$session,
    ]);

    $this->get(route('billing.success', ['session_id' => 'cs_other']))
        ->assertRedirect(route('billing.plans', ['processing' => 1]))
        ->assertInertiaFlashMissing('celebration')
        ->assertSessionHas('billing.awaiting_payment', true);

    expect($user->refresh()->hasAccess())->toBeFalse();
    $this->get(route('billing.plans', ['processing' => 1]))
        ->assertInertia(fn (Assert $page) => $page->where('processing', true));
})->with([
    'another customer' => [['customer' => 'cus_other', 'status' => 'complete', 'payment_status' => 'paid']],
    'payment pending' => [['customer' => 'cus_test', 'status' => 'complete', 'payment_status' => 'unpaid']],
]);

test('the paywall polling ends on the planner with the celebration once the payment is confirmed', function () {
    $this->actingAs(User::factory()->create(['lifetime_purchased_at' => now()]));

    $this->withSession(['billing.awaiting_payment' => true])
        ->get(route('billing.plans', ['processing' => 1]))
        ->assertRedirect(route('home'))
        ->assertInertiaFlash('celebration', ['plan' => 'lifetime'])
        ->assertSessionMissing('billing.awaiting_payment');
});

test('an account with a plan that opens the paywall goes to the planner without a celebration', function (array $query) {
    $this->actingAs(User::factory()->create(['lifetime_purchased_at' => now()]));

    $this->get(route('billing.plans', $query))
        ->assertRedirect(route('home'))
        ->assertInertiaFlashMissing('celebration');
})->with([
    'the paywall' => [[]],
    // A bookmarked or revisited polling URL, not started by a checkout: no second celebration.
    'the polling URL again' => [['processing' => 1]],
]);

test('Settings › Billing shows the weekly plan with its renewal date and the lifetime upgrade', function () {
    $this->actingAs(weeklySubscriber());
    $renewal = now()->addWeek()->startOfSecond();
    $this->stripe->on('get', '/v1/subscription_items/si_test', [
        'id' => 'si_test', 'object' => 'subscription_item', 'current_period_end' => $renewal->timestamp,
    ]);

    $this->get(route('billing.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/billing')
            ->where('plan', 'weekly')
            ->where('subscription.cancelled', false)
            ->where('subscription.renewsAt', $renewal->toAtomString())
            ->where('lifetimeOffer.price', '€16'));
});

test('Settings › Billing shows a lifetime plan without an upgrade', function () {
    $this->actingAs(User::factory()->create(['lifetime_purchased_at' => now()]));

    $this->get(route('billing.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('plan', 'lifetime')->where('lifetimeOffer', null));
});

test('Settings › Billing shows a Stripe plan without a store purchase', function () {
    $this->actingAs(User::factory()->create(['lifetime_purchased_at' => now()]));

    $this->get(route('billing.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('plan', 'lifetime')->where('storePurchase', null));
});

test('Settings › Billing shows a store subscription with its date and no lifetime upgrade', function (Store $store, StorePurchaseState $state, string $manageUrl) {
    config(['services.google_play.package_name' => 'com.example.plainweek']);
    $expiresAt = now()->addWeek()->startOfSecond();
    $user = User::factory()->create();
    giveStorePurchase($user, $store, Plan::Monthly, $state, $expiresAt);
    $this->actingAs($user);

    $this->get(route('billing.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/billing')
            ->where('plan', 'monthly')
            ->where('subscription', null)
            ->where('storePurchase', [
                'store' => $store->value,
                'plan' => 'monthly',
                'state' => $state->value,
                'expiresAt' => $expiresAt->toIso8601String(),
                'purchasedAt' => null,
                'manageUrl' => $manageUrl,
            ])
            ->where('renewingStoreSubscriptions', [])
            ->where('hasStripeCustomer', false)
            ->where('lifetimeOffer', null));
})->with([
    'App Store, renewing' => [Store::AppStore, StorePurchaseState::Active, APP_STORE_SUBSCRIPTIONS],
    'Google Play, renewing' => [Store::GooglePlay, StorePurchaseState::Active, PLAY_MONTHLY_SUBSCRIPTION],
    'App Store, cancelled' => [Store::AppStore, StorePurchaseState::Canceled, APP_STORE_SUBSCRIPTIONS],
    'Google Play, in its grace period' => [Store::GooglePlay, StorePurchaseState::GracePeriod, PLAY_MONTHLY_SUBSCRIPTION],
]);

test('the Google Play link lists every subscription without a package name', function () {
    config(['services.google_play.package_name' => '']);
    $user = User::factory()->create();
    giveStorePurchase($user, Store::GooglePlay, Plan::Monthly, StorePurchaseState::Active, now()->addMonth());
    $this->actingAs($user);

    $this->get(route('billing.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('storePurchase.manageUrl', 'https://play.google.com/store/account/subscriptions'));
});

test('Settings › Billing shows when a store lifetime was bought, when the store says', function () {
    $purchasedAt = now()->subDays(3)->startOfSecond();
    $user = User::factory()->create();
    giveStorePurchase($user, Store::AppStore, Plan::Lifetime, StorePurchaseState::Active, null, ['purchased_at' => $purchasedAt]);
    $this->actingAs($user);

    $this->get(route('billing.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('storePurchase.purchasedAt', $purchasedAt->toIso8601String())
        ->where('storePurchase.manageUrl', null));
});

test('a store subscription that keeps renewing next to the plan is pointed out', function (Closure $makeUser, string $plan) {
    config(['services.google_play.package_name' => 'com.example.plainweek']);
    $user = $makeUser();
    giveStorePurchase($user, Store::GooglePlay, Plan::Monthly, StorePurchaseState::Active, now()->addMonth());
    $this->actingAs($user);
    $this->stripe->on('get', '/v1/subscription_items/si_test', [
        'id' => 'si_test', 'object' => 'subscription_item', 'current_period_end' => now()->addWeek()->timestamp,
    ]);

    $this->get(route('billing.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('plan', $plan)
        ->has('renewingStoreSubscriptions', 1)
        ->where('renewingStoreSubscriptions.0.store', 'google_play')
        ->where('renewingStoreSubscriptions.0.plan', 'monthly')
        ->where('renewingStoreSubscriptions.0.manageUrl', PLAY_MONTHLY_SUBSCRIPTION));
})->with([
    'a web lifetime' => [fn () => User::factory()->create(['lifetime_purchased_at' => now()]), 'lifetime'],
    'a Stripe subscription' => [fn () => weeklySubscriber(), 'weekly'],
    'a store lifetime' => [function () {
        $user = User::factory()->create();
        giveStorePurchase($user, Store::AppStore, Plan::Lifetime, StorePurchaseState::Active, null);

        return $user;
    }, 'lifetime'],
    'a longer store subscription' => [function () {
        $user = User::factory()->create();
        giveStorePurchase($user, Store::AppStore, Plan::Monthly, StorePurchaseState::Active, now()->addMonths(2));

        return $user;
    }, 'monthly'],
]);

test('every store subscription that keeps renewing is pointed out, the longest first', function () {
    $user = User::factory()->create(['lifetime_purchased_at' => now()]);
    giveStorePurchase($user, Store::GooglePlay, Plan::Weekly, StorePurchaseState::GracePeriod, now()->subDay());
    giveStorePurchase($user, Store::AppStore, Plan::Monthly, StorePurchaseState::Active, now()->addMonth());
    $this->actingAs($user);

    $this->get(route('billing.edit'))->assertInertia(fn (Assert $page) => $page
        ->has('renewingStoreSubscriptions', 2)
        ->where('renewingStoreSubscriptions.0.store', 'app_store')
        ->where('renewingStoreSubscriptions.1.store', 'google_play')
        ->where('renewingStoreSubscriptions.1.state', 'grace_period'));
});

test('a store subscription that no longer renews is not pointed out', function (StorePurchaseState $state, ?Closure $expiresAt) {
    $user = User::factory()->create(['lifetime_purchased_at' => now()]);
    giveStorePurchase($user, Store::GooglePlay, Plan::Monthly, $state, $expiresAt === null ? now()->addMonth() : $expiresAt());
    $this->actingAs($user);

    $this->get(route('billing.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('plan', 'lifetime')
        ->where('renewingStoreSubscriptions', []));
})->with([
    'cancelled' => [StorePurchaseState::Canceled, null],
    'expired' => [StorePurchaseState::Expired, fn () => now()->subDay()],
]);

test('Settings › Billing shows a store lifetime without a date', function () {
    $user = User::factory()->create();
    giveStorePurchase($user, Store::GooglePlay, Plan::Lifetime, StorePurchaseState::Active, null);
    $this->actingAs($user);

    $this->get(route('billing.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('plan', 'lifetime')
            ->where('storePurchase', [
                'store' => 'google_play', 'plan' => 'lifetime', 'state' => 'active', 'expiresAt' => null, 'purchasedAt' => null, 'manageUrl' => null,
            ])
            ->where('lifetimeOffer', null));
});

test('Settings › Billing shows the Stripe plan when it wins over a store subscription', function () {
    $user = weeklySubscriber();
    giveStorePurchase($user, Store::AppStore, Plan::Monthly, StorePurchaseState::Active, now()->addMonth());
    $this->actingAs($user);
    $this->stripe->on('get', '/v1/subscription_items/si_test', [
        'id' => 'si_test', 'object' => 'subscription_item', 'current_period_end' => now()->addWeek()->timestamp,
    ]);

    $this->get(route('billing.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('plan', 'weekly')
            ->where('storePurchase', null)
            ->where('subscription.cancelled', false)
            ->where('lifetimeOffer.price', '€16'));
});

test('Settings › Billing shows a store lifetime over a Stripe subscription', function () {
    $user = weeklySubscriber();
    giveStorePurchase($user, Store::AppStore, Plan::Lifetime, StorePurchaseState::Active, null);
    $this->actingAs($user);
    $this->stripe->on('get', '/v1/subscription_items/si_test', [
        'id' => 'si_test', 'object' => 'subscription_item', 'current_period_end' => now()->addWeek()->timestamp,
    ]);

    $this->get(route('billing.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('plan', 'lifetime')
            ->where('storePurchase.store', 'app_store')
            ->where('storePurchase.expiresAt', null)
            ->where('hasStripeCustomer', true)
            ->where('lifetimeOffer', null));
});

test('Settings › Billing shows a web lifetime over a store subscription', function () {
    $user = User::factory()->create(['lifetime_purchased_at' => now()]);
    giveStorePurchase($user, Store::GooglePlay, Plan::Weekly, StorePurchaseState::Active, now()->addWeek());
    $this->actingAs($user);

    $this->get(route('billing.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('plan', 'lifetime')
            ->where('lifetimeSince', fn (?string $since) => $since !== null)
            ->where('storePurchase', null));
});

test('Settings › Billing ignores a store purchase that no longer gives access', function () {
    $user = User::factory()->create();
    giveStorePurchase($user, Store::AppStore, Plan::Monthly, StorePurchaseState::Expired, now()->subDay());
    $this->actingAs($user);

    $this->get(route('billing.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('plan', null)->where('storePurchase', null));
});

test('the portal opens for Stripe customers only', function () {
    $this->stripe->on('post', '/v1/billing_portal/sessions', ['id' => 'bps_test', 'object' => 'billing_portal.session', 'url' => 'https://billing.stripe.com/p/session/test']);

    $this->actingAs(User::factory()->create());
    $this->get(route('billing.portal'))->assertNotFound();

    $this->actingAs(weeklySubscriber());
    $this->get(route('billing.portal'))->assertRedirect('https://billing.stripe.com/p/session/test');
    expect($this->stripe->lastRequest('post', '/v1/billing_portal/sessions'))
        ->toMatchArray(['customer' => 'cus_test', 'return_url' => route('billing.edit')]);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function giveStorePurchase(User $user, Store $store, Plan $plan, StorePurchaseState $state, ?DateTimeInterface $expiresAt, array $attributes = []): void
{
    (new StorePurchase)->forceFill([
        'user_id' => $user->id,
        'store' => $store,
        'purchase_token' => "token-{$store->value}-{$plan->value}",
        'product_id' => $plan->storeProductId(),
        'state' => $state,
        'expires_at' => $expiresAt,
        ...$attributes,
    ])->save();
}
