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
     * Whether the plan is a Cashier subscription (type `default`) rather than a one-time payment. Weekly and Monthly
     * are the same subscription type on different prices.
     */
    public function isSubscription(): bool
    {
        return $this !== self::Lifetime;
    }
}
