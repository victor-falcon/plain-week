<?php

namespace App\Billing;

enum Plan: string
{
    case Weekly = 'weekly';
    case Monthly = 'monthly';
    case Lifetime = 'lifetime';

    /**
     * The Stripe lookup key of this plan's price.
     */
    public function lookupKey(): string
    {
        return (string) config("saas.prices.{$this->value}");
    }

    /**
     * The product id of this plan in the native apps' stores (Google Play, App Store).
     */
    public function storeProductId(): string
    {
        return "plainweek_{$this->value}";
    }

    /**
     * The plan a store product gives, or null for a product this server does not sell.
     */
    public static function fromStoreProductId(string $productId): ?self
    {
        foreach (self::cases() as $plan) {
            if ($plan->storeProductId() === $productId) {
                return $plan;
            }
        }

        return null;
    }

    /**
     * Whether the plan is a subscription (in Stripe, a Cashier subscription of type `default`) rather than a one-time
     * payment. Weekly and Monthly are the same subscription type on different prices.
     */
    public function isSubscription(): bool
    {
        return $this !== self::Lifetime;
    }
}
