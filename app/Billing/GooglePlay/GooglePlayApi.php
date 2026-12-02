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

    /**
     * `purchases.subscriptionsv2.cancel` as the developer (`DEVELOPER_REQUESTED_STOP_PAYMENTS`): the subscription stops
     * renewing and can't be restored; the paid period runs to its end, nothing is refunded. A subscription Google no
     * longer knows (404, 410) has nothing left to cancel and returns quietly.
     *
     * @throws GooglePlayUnavailable
     */
    public function cancelSubscription(string $purchaseToken): void;
}
