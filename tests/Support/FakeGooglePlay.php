<?php

namespace Tests\Support;

use App\Billing\GooglePlay\GooglePlayApi;
use App\Billing\GooglePlay\GooglePlayUnavailable;

/**
 * Google Play for tests: purchases are set by token, calls are recorded. Bound in place of the HTTP client by
 * `useGooglePlay()`.
 */
class FakeGooglePlay implements GooglePlayApi
{
    /** @var array<string, array<string, mixed>> */
    public array $subscriptions = [];

    /** @var array<string, array<string, mixed>> keyed by "<productId>/<token>" */
    public array $products = [];

    /** @var list<string> "subscription:<productId>/<token>" or "product:<productId>/<token>" */
    public array $acknowledged = [];

    /** @var list<string> purchase tokens */
    public array $cancelled = [];

    public bool $down = false;

    public bool $acknowledgeFails = false;

    /** Google refuses the cancel; with a state, the subscription is first moved to it (a change made meanwhile). */
    public bool $cancelFails = false;

    public ?string $stateWhenCancelFails = null;

    /**
     * @param  array<string, mixed>  $overrides
     */
    public function subscribe(string $token, string $productId = 'plainweek_monthly', array $overrides = []): self
    {
        $this->subscriptions[$token] = [
            'kind' => 'androidpublisher#subscriptionPurchaseV2',
            'subscriptionState' => 'SUBSCRIPTION_STATE_ACTIVE',
            'latestOrderId' => 'GPA.1234-5678-9012-34567',
            'acknowledgementState' => 'ACKNOWLEDGEMENT_STATE_PENDING',
            'lineItems' => [[
                'productId' => $productId,
                'expiryTime' => now()->addMonth()->toIso8601ZuluString('millisecond'),
                'autoRenewingPlan' => ['autoRenewEnabled' => true],
            ]],
            ...$overrides,
        ];

        return $this;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public function buy(string $token, string $productId = 'plainweek_lifetime', array $overrides = []): self
    {
        $this->products["{$productId}/{$token}"] = [
            'kind' => 'androidpublisher#productPurchase',
            'purchaseTimeMillis' => (string) now()->getTimestampMs(),
            'purchaseState' => 0,
            'consumptionState' => 0,
            'orderId' => 'GPA.9876-5432-1098-76543',
            'acknowledgementState' => 0,
            ...$overrides,
        ];

        return $this;
    }

    public function subscription(string $purchaseToken): ?array
    {
        $this->ensureUp();

        return $this->subscriptions[$purchaseToken] ?? null;
    }

    public function product(string $productId, string $purchaseToken): ?array
    {
        $this->ensureUp();

        return $this->products["{$productId}/{$purchaseToken}"] ?? null;
    }

    public function acknowledgeSubscription(string $productId, string $purchaseToken): void
    {
        $this->ensureAcknowledgeWorks();
        $this->acknowledged[] = "subscription:{$productId}/{$purchaseToken}";
        $this->subscriptions[$purchaseToken]['acknowledgementState'] = 'ACKNOWLEDGEMENT_STATE_ACKNOWLEDGED';
    }

    public function acknowledgeProduct(string $productId, string $purchaseToken): void
    {
        $this->ensureAcknowledgeWorks();
        $this->acknowledged[] = "product:{$productId}/{$purchaseToken}";
        $this->products["{$productId}/{$purchaseToken}"]['acknowledgementState'] = 1;
    }

    /**
     * Like Google: the subscription stops renewing; an unknown token is ignored.
     */
    public function cancelSubscription(string $purchaseToken): void
    {
        $this->ensureUp();

        if ($this->cancelFails) {
            if ($this->stateWhenCancelFails !== null && isset($this->subscriptions[$purchaseToken])) {
                $this->subscriptions[$purchaseToken]['subscriptionState'] = $this->stateWhenCancelFails;
            }

            throw new GooglePlayUnavailable('Cancel refused (fake).');
        }

        if (! isset($this->subscriptions[$purchaseToken])) {
            return;
        }

        $this->cancelled[] = $purchaseToken;
        $this->subscriptions[$purchaseToken]['subscriptionState'] = 'SUBSCRIPTION_STATE_CANCELED';
        $this->subscriptions[$purchaseToken]['lineItems'][0]['autoRenewingPlan']['autoRenewEnabled'] = false;
    }

    private function ensureUp(): void
    {
        if ($this->down) {
            throw new GooglePlayUnavailable('Google Play is down (fake).');
        }
    }

    private function ensureAcknowledgeWorks(): void
    {
        $this->ensureUp();

        if ($this->acknowledgeFails) {
            throw new GooglePlayUnavailable('Acknowledge failed (fake).');
        }
    }
}
