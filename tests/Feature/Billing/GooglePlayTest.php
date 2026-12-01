<?php

use App\Billing\StorePurchaseState;
use App\Mail\WelcomeEmail;
use App\Models\StorePurchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeStripe;

uses(RefreshDatabase::class);

beforeEach(function () {
    usePassportKeys();
    enableSaas(monthly: true);
    // A fixed clock: expiries are compared to the second.
    $this->travelTo(new DateTimeImmutable('2026-12-02T12:00:00Z'));
    Mail::fake();
    $this->play = useGooglePlay();
    $this->user = User::factory()->create();
    $this->token = personalToken($this->user);
});

afterEach(fn () => FakeStripe::uninstall());

/**
 * Reports a Google Play purchase as the Android app does, with `$token` (the test user's by default).
 */
function reportPlayPurchase(string $productId, string $purchaseToken, ?string $token = null): TestResponse
{
    return test()->postJson(
        route('api.billing.google-play'),
        ['product_id' => $productId, 'purchase_token' => $purchaseToken],
        apiAuth($token ?? test()->token),
    );
}

function playSubscriptionNotification(string $purchaseToken, int $type, string $productId = 'plainweek_monthly'): TestResponse
{
    return playNotification(['subscriptionNotification' => [
        'version' => '1.0', 'notificationType' => $type, 'purchaseToken' => $purchaseToken, 'subscriptionId' => $productId,
    ]]);
}

describe('verifying a purchase', function () {
    test('a monthly subscription gives access: it is stored, acknowledged and the account answers monthly', function () {
        $this->play->subscribe('token-monthly');

        reportPlayPurchase('plainweek_monthly', 'token-monthly')
            ->assertOk()
            ->assertJsonPath('purchase.productId', 'plainweek_monthly')
            ->assertJsonPath('purchase.state', 'active')
            ->assertJsonPath('purchase.expiresAt', now()->addMonth()->toIso8601ZuluString())
            ->assertJsonPath('account', ['hasAccess' => true, 'plan' => 'monthly', 'free' => null]);

        $purchase = StorePurchase::sole();
        expect($purchase->user_id)->toBe($this->user->id)
            ->and($purchase->store->value)->toBe('google_play')
            ->and($purchase->order_id)->toBe('GPA.1234-5678-9012-34567')
            ->and($purchase->acknowledged_at)->not->toBeNull()
            ->and($this->play->acknowledged)->toBe(['subscription:plainweek_monthly/token-monthly']);

        $this->getJson(route('api.me'), apiAuth($this->token))
            ->assertJsonPath('account', ['hasAccess' => true, 'plan' => 'monthly', 'free' => null])
            ->assertJsonMissingPath('user.store_purchases')
            ->assertJsonMissingPath('user.storePurchases');

        Mail::assertQueued(WelcomeEmail::class, fn (WelcomeEmail $mail) => $mail->hasTo($this->user->email));
    });

    test('a weekly subscription answers weekly', function () {
        $this->play->subscribe('token-weekly', 'plainweek_weekly', [
            'lineItems' => [['productId' => 'plainweek_weekly', 'expiryTime' => now()->addWeek()->toIso8601ZuluString()]],
        ]);

        reportPlayPurchase('plainweek_weekly', 'token-weekly')->assertOk()->assertJsonPath('account.plan', 'weekly');
    });

    test('lifetime is verified as a one-time product, acknowledged and has no end', function () {
        $this->play->buy('token-lifetime');

        reportPlayPurchase('plainweek_lifetime', 'token-lifetime')
            ->assertOk()
            ->assertJsonPath('purchase.expiresAt', null)
            ->assertJsonPath('account.plan', 'lifetime');

        expect($this->play->acknowledged)->toBe(['product:plainweek_lifetime/token-lifetime'])
            ->and($this->user->fresh()->hasLifetime())->toBeFalse('the Stripe lifetime column is left alone');
    });

    test('an already acknowledged purchase is not acknowledged again', function () {
        $this->play->subscribe('token-acked', overrides: ['acknowledgementState' => 'ACKNOWLEDGEMENT_STATE_ACKNOWLEDGED']);

        reportPlayPurchase('plainweek_monthly', 'token-acked')->assertOk();

        expect($this->play->acknowledged)->toBe([])
            ->and(StorePurchase::sole()->acknowledged_at)->not->toBeNull();
    });

    test('reporting the same purchase again updates its row', function () {
        $this->play->subscribe('token-monthly');
        reportPlayPurchase('plainweek_monthly', 'token-monthly')->assertOk();

        $this->travel(1)->month();
        $this->play->subscribe('token-monthly', overrides: ['acknowledgementState' => 'ACKNOWLEDGEMENT_STATE_ACKNOWLEDGED']);
        reportPlayPurchase('plainweek_monthly', 'token-monthly')->assertOk()->assertJsonPath('account.plan', 'monthly');

        expect(StorePurchase::count())->toBe(1)
            ->and(StorePurchase::sole()->expires_at->toIso8601ZuluString())->toBe(now()->addMonth()->toIso8601ZuluString());
    });

    test('a purchase Google does not know, or of another product, is refused', function () {
        $this->play->subscribe('token-weekly', 'plainweek_weekly');

        reportPlayPurchase('plainweek_monthly', 'token-unknown')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'purchase_not_found')
            ->assertJsonValidationErrors('purchase_token');
        reportPlayPurchase('plainweek_monthly', 'token-weekly')->assertUnprocessable()->assertJsonValidationErrors('purchase_token');
        reportPlayPurchase('plainweek_lifetime', 'token-weekly')->assertUnprocessable()->assertJsonValidationErrors('purchase_token');

        expect(StorePurchase::count())->toBe(0);
    });

    test('the request is validated', function () {
        reportPlayPurchase('plainweek_yearly', 'token')->assertUnprocessable()->assertJsonValidationErrors('product_id');
        reportPlayPurchase('plainweek_monthly', str_repeat('a', 513))->assertUnprocessable()->assertJsonValidationErrors('purchase_token');
    });

    test('a purchase already linked to another account is refused', function () {
        $this->play->subscribe('token-monthly');
        $other = User::factory()->create();
        reportPlayPurchase('plainweek_monthly', 'token-monthly', personalToken($other))->assertOk();

        reportPlayPurchase('plainweek_monthly', 'token-monthly')
            ->assertStatus(409)
            ->assertJsonPath('code', 'purchase_owned_by_another_account');

        expect(StorePurchase::sole()->user_id)->toBe($other->id)
            ->and($this->user->fresh()->hasAccess())->toBeFalse();
    });

    test('a pending purchase is stored without access and acknowledged once Google says it is paid', function () {
        $this->play->subscribe('token-pending', overrides: ['subscriptionState' => 'SUBSCRIPTION_STATE_PENDING']);

        reportPlayPurchase('plainweek_monthly', 'token-pending')
            ->assertOk()
            ->assertJsonPath('purchase.state', 'pending')
            ->assertJsonPath('account.hasAccess', false)
            ->assertJsonPath('account.free.weeklyLimit', 5);

        expect($this->play->acknowledged)->toBe([]);

        $this->play->subscribe('token-pending');
        playSubscriptionNotification('token-pending', 4)->assertNoContent(); // SUBSCRIPTION_PURCHASED

        expect(StorePurchase::sole()->state)->toBe(StorePurchaseState::Active)
            ->and($this->play->acknowledged)->toBe(['subscription:plainweek_monthly/token-pending'])
            ->and($this->user->fresh()->plan()?->value)->toBe('monthly');
    });

    test('an acknowledge that fails still gives access and is retried by the next notification', function () {
        $this->play->subscribe('token-monthly');
        $this->play->acknowledgeFails = true;

        reportPlayPurchase('plainweek_monthly', 'token-monthly')->assertOk()->assertJsonPath('account.hasAccess', true);
        expect(StorePurchase::sole()->acknowledged_at)->toBeNull();

        $this->play->acknowledgeFails = false;
        playSubscriptionNotification('token-monthly', 2)->assertNoContent(); // SUBSCRIPTION_RENEWED

        expect(StorePurchase::sole()->acknowledged_at)->not->toBeNull();
    });

    test('Google being unreachable answers 503 and stores nothing', function () {
        $this->play->subscribe('token-monthly');
        $this->play->down = true;

        reportPlayPurchase('plainweek_monthly', 'token-monthly')->assertStatus(503)->assertJsonPath('code', 'store_unavailable');

        expect(StorePurchase::count())->toBe(0);
    });

    test('a new purchase that replaces another (upgrade, resubscribe) ends the old one', function () {
        $this->play->subscribe('token-weekly', 'plainweek_weekly');
        reportPlayPurchase('plainweek_weekly', 'token-weekly')->assertOk();

        $this->play->subscribe('token-monthly', overrides: ['linkedPurchaseToken' => 'token-weekly']);
        reportPlayPurchase('plainweek_monthly', 'token-monthly')->assertOk()->assertJsonPath('account.plan', 'monthly');

        expect(StorePurchase::firstWhere('product_id', 'plainweek_weekly')->state)->toBe(StorePurchaseState::Replaced);
    });

    test('a pending replacement leaves the purchase it replaces running', function () {
        $this->play->subscribe('token-weekly', 'plainweek_weekly');
        reportPlayPurchase('plainweek_weekly', 'token-weekly')->assertOk();

        $this->play->subscribe('token-monthly', overrides: ['linkedPurchaseToken' => 'token-weekly', 'subscriptionState' => 'SUBSCRIPTION_STATE_PENDING']);
        reportPlayPurchase('plainweek_monthly', 'token-monthly')->assertOk()->assertJsonPath('account.plan', 'weekly');

        expect(StorePurchase::firstWhere('product_id', 'plainweek_weekly')->state)->toBe(StorePurchaseState::Active);
    });

    test('it answers 503 while Google Play is not configured and 404 with SaaS mode off', function () {
        config(['services.google_play.service_account_json' => null]);
        reportPlayPurchase('plainweek_monthly', 'token')->assertStatus(503)->assertJsonPath('code', 'store_not_configured');

        config(['saas.enabled' => false]);
        reportPlayPurchase('plainweek_monthly', 'token')->assertNotFound();
    });

    test('it needs a token', function () {
        app('auth')->forgetGuards();

        $this->postJson(route('api.billing.google-play'), ['product_id' => 'plainweek_monthly', 'purchase_token' => 'x'])
            ->assertUnauthorized();
    });
});

describe('entitlement', function () {
    test('a Play subscription lifts the free tier: new tasks over the weekly limit sync', function () {
        // Made after signing up, so they count.
        $tasks = array_map(fn () => wireTask(['created_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z')]), range(1, 6));
        $this->postJson(route('api.sync.push'), ['tasks' => $tasks], apiAuth($this->token))
            ->assertOk()
            ->assertJsonCount(1, 'limited');

        $this->play->subscribe('token-monthly');
        reportPlayPurchase('plainweek_monthly', 'token-monthly')->assertOk();

        $this->postJson(route('api.sync.push'), ['tasks' => [$tasks[5]]], apiAuth($this->token))
            ->assertOk()
            ->assertJsonPath('applied', [$tasks[5]['id']])
            ->assertJsonMissingPath('limited')
            ->assertJsonMissingPath('free');
    });

    test('an expired subscription gives no access: the account is free again', function () {
        $this->play->subscribe('token-monthly');
        reportPlayPurchase('plainweek_monthly', 'token-monthly')->assertOk();

        $this->travelTo(now()->addMonth()->addMinute());

        $this->getJson(route('api.me'), apiAuth($this->token))
            ->assertJsonPath('account.hasAccess', false)
            ->assertJsonPath('account.plan', null)
            ->assertJsonPath('account.free.weeklyLimit', 5);
    });

    test('lifetime on Play wins over a Stripe subscription', function () {
        $user = monthlySubscriber();
        $this->play->buy('token-lifetime');

        reportPlayPurchase('plainweek_lifetime', 'token-lifetime', personalToken($user))
            ->assertOk()
            ->assertJsonPath('account.plan', 'lifetime');
    });

    test('a Stripe subscription comes before a Play subscription', function () {
        $user = weeklySubscriber();
        $this->play->subscribe('token-monthly');

        reportPlayPurchase('plainweek_monthly', 'token-monthly', personalToken($user))
            ->assertOk()
            ->assertJsonPath('account.plan', 'weekly');
    });

    test('a Play subscriber gets access on the web and is not sold a second subscription there', function () {
        $this->play->subscribe('token-monthly');
        reportPlayPurchase('plainweek_monthly', 'token-monthly')->assertOk();
        app('auth')->forgetGuards();

        $this->actingAs($this->user->fresh());

        $this->getJson(route('sync.pull'))->assertOk();
        $this->postJson(route('billing.checkout', 'weekly'))->assertStatus(409);
        $this->postJson(route('billing.checkout', 'lifetime'))->assertOk();
    });

    test('Play lifetime is not sold again on the web', function () {
        $this->play->buy('token-lifetime');
        reportPlayPurchase('plainweek_lifetime', 'token-lifetime')->assertOk();
        app('auth')->forgetGuards();

        $this->actingAs($this->user->fresh())->postJson(route('billing.checkout', 'lifetime'))->assertStatus(409);
    });
});

describe('real-time developer notifications', function () {
    beforeEach(function () {
        $this->play->subscribe('token-monthly');
        reportPlayPurchase('plainweek_monthly', 'token-monthly')->assertOk();
    });

    test('a renewal moves the end of the paid period', function () {
        $this->play->subscribe('token-monthly', overrides: [
            'acknowledgementState' => 'ACKNOWLEDGEMENT_STATE_ACKNOWLEDGED',
            'lineItems' => [['productId' => 'plainweek_monthly', 'expiryTime' => now()->addMonths(2)->toIso8601ZuluString()]],
        ]);

        playSubscriptionNotification('token-monthly', 2)->assertNoContent(); // SUBSCRIPTION_RENEWED

        expect(StorePurchase::sole()->expires_at->toIso8601ZuluString())->toBe(now()->addMonths(2)->toIso8601ZuluString());
    });

    test('a cancellation keeps access until the paid period ends', function () {
        $this->play->subscribe('token-monthly', overrides: ['subscriptionState' => 'SUBSCRIPTION_STATE_CANCELED']);

        playSubscriptionNotification('token-monthly', 3)->assertNoContent(); // SUBSCRIPTION_CANCELED

        expect(StorePurchase::sole()->state)->toBe(StorePurchaseState::Canceled)
            ->and($this->user->fresh()->hasAccess())->toBeTrue();

        $this->travelTo(now()->addMonth()->addMinute());
        expect($this->user->fresh()->hasAccess())->toBeFalse();
    });

    test('an expiry or a hold ends access', function (string $state) {
        $this->play->subscribe('token-monthly', overrides: ['subscriptionState' => $state]);

        playSubscriptionNotification('token-monthly', 13)->assertNoContent(); // SUBSCRIPTION_EXPIRED

        expect($this->user->fresh()->hasAccess())->toBeFalse();
    })->with(['SUBSCRIPTION_STATE_EXPIRED', 'SUBSCRIPTION_STATE_ON_HOLD']);

    test('a subscription Google no longer knows expires only once its paid period is over', function () {
        unset($this->play->subscriptions['token-monthly']);

        // Still paid: a missing answer looks like a misconfiguration, so Pub/Sub retries and access stays.
        playSubscriptionNotification('token-monthly', 13)->assertStatus(503);
        expect(StorePurchase::sole()->state)->toBe(StorePurchaseState::Active);

        $this->travelTo(now()->addMonth()->addMinute());
        playSubscriptionNotification('token-monthly', 13)->assertNoContent();
        expect(StorePurchase::sole()->state)->toBe(StorePurchaseState::Expired);
    });

    test('in its grace period a subscription keeps access past its expiry, for at most 30 days', function () {
        $this->play->subscribe('token-monthly', overrides: [
            'subscriptionState' => 'SUBSCRIPTION_STATE_IN_GRACE_PERIOD',
            'lineItems' => [['productId' => 'plainweek_monthly', 'expiryTime' => now()->subDay()->toIso8601ZuluString()]],
        ]);

        playSubscriptionNotification('token-monthly', 6)->assertNoContent(); // SUBSCRIPTION_IN_GRACE_PERIOD

        expect(StorePurchase::sole()->state)->toBe(StorePurchaseState::GracePeriod)
            ->and($this->user->fresh()->hasAccess())->toBeTrue();

        $this->travelTo(now()->addDays(29)->addMinute());
        expect($this->user->fresh()->hasAccess())->toBeFalse();
    });

    test('a voided purchase (refund, chargeback) is verified again: a refunded lifetime is revoked', function () {
        $this->play->buy('token-lifetime');
        reportPlayPurchase('plainweek_lifetime', 'token-lifetime')->assertOk();
        $this->play->buy('token-lifetime', overrides: ['purchaseState' => 1]);

        playNotification(['voidedPurchaseNotification' => [
            'purchaseToken' => 'token-lifetime', 'orderId' => 'GPA.9876-5432-1098-76543', 'productType' => 2, 'refundType' => 1,
        ]])->assertNoContent();

        expect(StorePurchase::firstWhere('purchase_token', 'token-lifetime')->state)->toBe(StorePurchaseState::Revoked)
            ->and($this->user->fresh()->plan()?->value)->toBe('monthly');
    });

    test('a voided old order of a subscription that Google still shows active leaves it running', function () {
        playNotification(['voidedPurchaseNotification' => [
            'purchaseToken' => 'token-monthly', 'orderId' => 'GPA.1234-5678-9012-34567..0', 'productType' => 1, 'refundType' => 1,
        ]])->assertNoContent();

        expect(StorePurchase::sole()->state)->toBe(StorePurchaseState::Active);
    });

    test('a refunded lifetime product is revoked when re-verified', function () {
        $this->play->buy('token-lifetime');
        reportPlayPurchase('plainweek_lifetime', 'token-lifetime')->assertOk();
        $this->play->buy('token-lifetime', overrides: ['purchaseState' => 1]);

        playNotification(['oneTimeProductNotification' => [
            'version' => '1.0', 'notificationType' => 2, 'purchaseToken' => 'token-lifetime', 'sku' => 'plainweek_lifetime',
        ]])->assertNoContent();

        expect(StorePurchase::firstWhere('purchase_token', 'token-lifetime')->state)->toBe(StorePurchaseState::Revoked);
    });

    test('notifications for unknown purchases, other apps and tests are acknowledged and ignored', function () {
        playSubscriptionNotification('token-not-reported', 4)->assertNoContent();
        playNotification(['testNotification' => ['version' => '1.0']])->assertNoContent();
        playNotification(['packageName' => 'com.example.other', 'subscriptionNotification' => [
            'notificationType' => 13, 'purchaseToken' => 'token-monthly', 'subscriptionId' => 'plainweek_monthly',
        ]])->assertNoContent();
        $this->postJson('/google-play/rtdn?token=rtdn-secret', ['message' => ['data' => 'not base64 json']])->assertNoContent();

        expect(StorePurchase::count())->toBe(1)
            ->and(StorePurchase::sole()->state)->toBe(StorePurchaseState::Active);
    });

    test('Google being unreachable answers 503 so Pub/Sub retries', function () {
        $this->play->down = true;

        playSubscriptionNotification('token-monthly', 2)->assertStatus(503);
    });

    test('the shared token is required', function () {
        playNotification(['subscriptionNotification' => ['purchaseToken' => 'token-monthly']], token: 'wrong')->assertForbidden();
        playNotification(['subscriptionNotification' => ['purchaseToken' => 'token-monthly']], token: null)->assertForbidden();

        config(['services.google_play.rtdn_token' => null]);
        playNotification(['subscriptionNotification' => ['purchaseToken' => 'token-monthly']])->assertStatus(503);

        config(['saas.enabled' => false]);
        playNotification(['subscriptionNotification' => ['purchaseToken' => 'token-monthly']])->assertNotFound();
    });
});

test('deleting the account deletes its store purchases', function () {
    $this->play->subscribe('token-monthly');
    reportPlayPurchase('plainweek_monthly', 'token-monthly')->assertOk();

    $this->user->delete();

    expect(StorePurchase::count())->toBe(0);
});
