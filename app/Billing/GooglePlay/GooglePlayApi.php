<?php

namespace App\Billing\GooglePlay;

/**
 * The Google Play Developer API calls the server needs, for the configured package. Answers are the API's JSON as
 * arrays. Tests replace it with `Tests\Support\FakeGooglePlay`.
 */
interface GooglePlayApi
{
    /**
     * `purchases.subscriptionsv2.get`: a `SubscriptionPurchaseV2`, or null when Google knows no such purchase.
     *
     * @return array<string, mixed>|null
     *
     * @throws GooglePlayUnavailable
     */
    public function subscription(string $purchaseToken): ?array;

    /**
     * `purchases.products.get`: a `ProductPurchase`, or null when Google knows no such purchase.
     *
     * @return array<string, mixed>|null
     *
     * @throws GooglePlayUnavailable
     */
    public function product(string $productId, string $purchaseToken): ?array;

    /**
     * `purchases.subscriptions.acknowledge`.
     *
     * @throws GooglePlayUnavailable
     */
    public function acknowledgeSubscription(string $productId, string $purchaseToken): void;

    /**
     * `purchases.products.acknowledge`.
     *
     * @throws GooglePlayUnavailable
     */
    public function acknowledgeProduct(string $productId, string $purchaseToken): void;
}
