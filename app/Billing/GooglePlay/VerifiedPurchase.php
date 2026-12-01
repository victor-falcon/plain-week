<?php

namespace App\Billing\GooglePlay;

use App\Billing\StorePurchaseState;
use Carbon\CarbonImmutable;

/**
 * What Google Play says about a purchase, read from the Developer API's answer.
 */
final readonly class VerifiedPurchase
{
    public function __construct(
        public string $productId,
        public StorePurchaseState $state,
        public ?CarbonImmutable $expiresAt,
        public ?string $orderId,
        public bool $acknowledged,
        public ?string $linkedPurchaseToken = null,
    ) {}

    /**
     * From a `SubscriptionPurchaseV2`. The product is the line item's (one per purchase for these plans); the paid
     * period ends at the latest line item expiry.
     *
     * @param  array<string, mixed>  $purchase
     */
    public static function fromSubscription(array $purchase): self
    {
        /** @var list<array<string, mixed>> $lineItems */
        $lineItems = is_array($purchase['lineItems'] ?? null) ? array_values($purchase['lineItems']) : [];
        $expiries = array_filter(array_map(
            fn (array $item) => is_string($item['expiryTime'] ?? null) ? CarbonImmutable::parse($item['expiryTime']) : null,
            $lineItems,
        ));

        return new self(
            productId: (string) ($lineItems[0]['productId'] ?? ''),
            state: match ($purchase['subscriptionState'] ?? null) {
                'SUBSCRIPTION_STATE_ACTIVE' => StorePurchaseState::Active,
                'SUBSCRIPTION_STATE_CANCELED' => StorePurchaseState::Canceled,
                'SUBSCRIPTION_STATE_IN_GRACE_PERIOD' => StorePurchaseState::GracePeriod,
                'SUBSCRIPTION_STATE_ON_HOLD' => StorePurchaseState::OnHold,
                'SUBSCRIPTION_STATE_PAUSED' => StorePurchaseState::Paused,
                'SUBSCRIPTION_STATE_PENDING' => StorePurchaseState::Pending,
                // Expired, a pending purchase that was cancelled, or a state Google adds later: no access.
                default => StorePurchaseState::Expired,
            },
            expiresAt: $expiries === [] ? null : max($expiries),
            orderId: is_string($purchase['latestOrderId'] ?? null) ? $purchase['latestOrderId'] : null,
            acknowledged: ($purchase['acknowledgementState'] ?? null) === 'ACKNOWLEDGEMENT_STATE_ACKNOWLEDGED',
            linkedPurchaseToken: is_string($purchase['linkedPurchaseToken'] ?? null) ? $purchase['linkedPurchaseToken'] : null,
        );
    }

    /**
     * From a `ProductPurchase` (lifetime): `purchaseState` 0 purchased, 1 canceled (refunded), 2 pending. Anything
     * else gives no access but never revokes.
     *
     * @param  array<string, mixed>  $purchase
     */
    public static function fromProduct(string $productId, array $purchase): self
    {
        return new self(
            productId: $productId,
            state: match ((int) ($purchase['purchaseState'] ?? -1)) {
                0 => StorePurchaseState::Active,
                1 => StorePurchaseState::Revoked,
                default => StorePurchaseState::Pending,
            },
            expiresAt: null,
            orderId: is_string($purchase['orderId'] ?? null) ? $purchase['orderId'] : null,
            acknowledged: (int) ($purchase['acknowledgementState'] ?? 0) === 1,
        );
    }
}
