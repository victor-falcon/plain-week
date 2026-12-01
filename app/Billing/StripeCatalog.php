<?php

namespace App\Billing;

use Illuminate\Support\Facades\Cache;
use Laravel\Cashier\Cashier;
use RuntimeException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Price;

/**
 * Stripe prices and the launch coupon, looked up by their configured keys and
 * cached for an hour so the paywall does not call Stripe on every visit.
 */
class StripeCatalog
{
    private const TTL_SECONDS = 3600;

    private const RETRY_SECONDS = 60;

    private const UNREACHABLE_KEY = 'saas.price.unreachable';

    public function priceId(Plan $plan): string
    {
        return $this->price($plan)['id'];
    }

    /**
     * @return array{id: string, amount: int, currency: string, product: string}
     */
    public function price(Plan $plan): array
    {
        return $this->find($plan) ?? throw new RuntimeException("No active Stripe price has the lookup key [{$plan->lookupKey()}].");
    }

    /**
     * Whether the plan can be sold: its price exists in Stripe. Monthly is optional, so production keeps working before
     * its price is created; it shows up within the cache time once it is.
     */
    public function sells(Plan $plan): bool
    {
        return $this->find($plan) !== null;
    }

    /**
     * The subscription plan of a subscription's Stripe price, by the price's billing interval: Monthly for a monthly
     * price, Weekly otherwise. By interval rather than by the current lookup key, so a subscriber on an archived or
     * replaced price keeps their plan. The interval of a price never changes, so it is cached for good. Never fails:
     * while Stripe cannot be asked it answers Weekly (access does not depend on it, see `User::hasAccess()`).
     */
    public function subscriptionPlan(?string $priceId): Plan
    {
        // Called on every page of a subscriber: after a failure, wait a minute before asking Stripe again.
        if ($priceId === null || Cache::has(self::UNREACHABLE_KEY)) {
            return Plan::Weekly;
        }

        try {
            $interval = Cache::rememberForever(
                "saas.price-interval.{$priceId}",
                fn () => (string) Cashier::stripe()->prices->retrieve($priceId)->recurring?->interval,
            );
        } catch (ApiErrorException $e) {
            report($e);
            Cache::put(self::UNREACHABLE_KEY, true, self::RETRY_SECONDS);

            return Plan::Weekly;
        }

        return $interval === 'month' ? Plan::Monthly : Plan::Weekly;
    }

    /**
     * The plan's active price, or null when Stripe has none with its lookup key. Both answers are cached, so a
     * missing (optional) price does not call Stripe on every visit.
     *
     * @return array{id: string, amount: int, currency: string, product: string}|null
     *
     * @throws ApiErrorException
     */
    public function find(Plan $plan): ?array
    {
        $key = $plan->lookupKey();

        /** @var array{id: string, amount: int, currency: string, product: string}|false $price */
        // v3: a missing price is cached as `false`; v2 entries only held found prices.
        $price = Cache::remember("saas.price.v3.{$key}", self::TTL_SECONDS, function () use ($key) {
            /** @var Price|null $price */
            $price = Cashier::stripe()->prices->all(['lookup_keys' => [$key], 'active' => true, 'limit' => 1])->first();

            return $price === null ? false : [
                'id' => $price->id,
                'amount' => (int) $price->unit_amount,
                'currency' => $price->currency,
                'product' => is_string($price->product) ? $price->product : $price->product->id,
            ];
        });

        return $price === false ? null : $price;
    }

    /**
     * Percent off of the launch coupon, or null when there is none.
     */
    public function launchDiscountPercent(): ?float
    {
        $coupon = config('saas.launch_coupon');

        if (! is_string($coupon)) {
            return null;
        }

        // Only percent-off coupons are supported; a missing or expired one means no discount.
        $percent = Cache::remember("saas.coupon.{$coupon}", self::TTL_SECONDS, function () use ($coupon) {
            try {
                $stripeCoupon = Cashier::stripe()->coupons->retrieve($coupon);
            } catch (InvalidRequestException $e) {
                report($e);

                return 0.0;
            }

            return $stripeCoupon->valid ? (float) $stripeCoupon->percent_off : 0.0;
        });

        return $percent > 0 ? (float) $percent : null;
    }
}
