<?php

namespace App\Billing\GooglePlay;

use App\Billing\Plan;
use App\Billing\Store;
use App\Billing\StorePurchaseState;
use App\Billing\WelcomeNewAccount;
use App\Models\StorePurchase;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Google Play purchases as entitlements (docs/saas.md#google-play): verifies a purchase the app reports with the
 * Developer API, stores where it stands, acknowledges it, and refreshes it when a real-time developer notification
 * names it.
 */
class GooglePlayPurchases
{
    public function __construct(
        private readonly GooglePlayApi $api,
        private readonly WelcomeNewAccount $welcome,
    ) {}

    /**
     * Verifies a purchase the app made or restored for `$user` and stores it (idempotent: the same token updates its
     * row).
     *
     * @throws PurchaseNotFound when Google knows no such purchase of that product
     * @throws PurchaseBelongsToAnotherAccount when another account already reported the token
     * @throws GooglePlayUnavailable
     */
    public function verify(User $user, string $productId, string $purchaseToken): StorePurchase
    {
        $plan = Plan::fromStoreProductId($productId) ?? throw new PurchaseNotFound;

        $this->ensureNotOwnedByAnother($user, $this->findByToken($purchaseToken));

        $verified = $this->fetch($plan, $productId, $purchaseToken);

        if ($verified === null || $verified->productId !== $productId) {
            throw new PurchaseNotFound;
        }

        $purchase = $this->findOrCreate($user, $productId, $purchaseToken, $verified);

        // Two accounts reporting the same token at once: the first one stored keeps it.
        $this->ensureNotOwnedByAnother($user, $purchase);

        $this->apply($purchase, $verified);

        // The caller answers with the account: it must see the purchase just stored.
        $user->unsetRelation('storePurchases');

        return $purchase;
    }

    /**
     * Asks Google again about a stored purchase (a notification named it, including a voided purchase: a refund or
     * chargeback shows as an expired subscription or a cancelled product) and stores the answer.
     *
     * @throws GooglePlayUnavailable when Google cannot be asked, or does not know a purchase that should still run
     */
    public function refresh(StorePurchase $purchase): void
    {
        $plan = $purchase->plan();

        if ($plan === null) {
            return;
        }

        $verified = $this->fetch($plan, $purchase->product_id, $purchase->purchase_token);

        if ($verified !== null) {
            $this->apply($purchase, $verified);

            return;
        }

        // Google forgets subscriptions some time after they end. One that should still run is never ended on a
        // missing answer (a misconfiguration looks the same): it is retried instead.
        if ($plan->isSubscription() && $purchase->expires_at?->isPast() !== false) {
            $purchase->update(['state' => StorePurchaseState::Expired]);

            return;
        }

        throw new GooglePlayUnavailable("Google Play does not know the stored purchase #{$purchase->id} ({$purchase->product_id}).");
    }

    public function findByToken(string $purchaseToken): ?StorePurchase
    {
        return StorePurchase::query()
            ->where('store', Store::GooglePlay)
            ->where('purchase_token', $purchaseToken)
            ->first();
    }

    /**
     * The stored row of the token, or a new one for `$user`. A concurrent report of the same token may store it first:
     * the unique index makes that one win.
     */
    private function findOrCreate(User $user, string $productId, string $purchaseToken, VerifiedPurchase $verified): StorePurchase
    {
        $purchase = $this->findByToken($purchaseToken);

        if ($purchase !== null) {
            return $purchase;
        }

        $purchase = new StorePurchase([
            'store' => Store::GooglePlay,
            'product_id' => $productId,
            'purchase_token' => $purchaseToken,
            'state' => $verified->state,
        ]);
        $purchase->user_id = $user->id;

        try {
            $purchase->save();
        } catch (UniqueConstraintViolationException $e) {
            return $this->findByToken($purchaseToken) ?? throw $e;
        }

        return $purchase;
    }

    private function fetch(Plan $plan, string $productId, string $purchaseToken): ?VerifiedPurchase
    {
        if ($plan->isSubscription()) {
            $purchase = $this->api->subscription($purchaseToken);

            return $purchase === null ? null : VerifiedPurchase::fromSubscription($purchase);
        }

        $purchase = $this->api->product($productId, $purchaseToken);

        return $purchase === null ? null : VerifiedPurchase::fromProduct($productId, $purchase);
    }

    private function apply(StorePurchase $purchase, VerifiedPurchase $verified): void
    {
        $purchase->fill([
            'state' => $verified->state,
            'expires_at' => $verified->expiresAt,
            'order_id' => $verified->orderId ?? $purchase->order_id,
            'acknowledged_at' => $verified->acknowledged ? ($purchase->acknowledged_at ?? now()) : $purchase->acknowledged_at,
        ])->save();

        $this->acknowledge($purchase);

        // A resubscribe, upgrade or downgrade: once the new purchase gives access, the one it replaces no longer does
        // (a pending upgrade leaves the paid one running).
        if ($verified->linkedPurchaseToken !== null && $verified->state->grantsAccess()) {
            StorePurchase::query()
                ->where('store', Store::GooglePlay)
                ->where('purchase_token', $verified->linkedPurchaseToken)
                ->where('user_id', $purchase->user_id)
                ->update(['state' => StorePurchaseState::Replaced]);
        }

        $user = $purchase->user;
        $user->unsetRelation('storePurchases');
        ($this->welcome)($user);
    }

    /**
     * Google refunds a purchase that is not acknowledged within three days. A failure is reported and retried by the
     * next verification or notification of the purchase; it never fails the purchase itself.
     */
    private function acknowledge(StorePurchase $purchase): void
    {
        if ($purchase->acknowledged_at !== null || ! $purchase->state->grantsAccess()) {
            return;
        }

        try {
            if ($purchase->plan()?->isSubscription() === true) {
                $this->api->acknowledgeSubscription($purchase->product_id, $purchase->purchase_token);
            } else {
                $this->api->acknowledgeProduct($purchase->product_id, $purchase->purchase_token);
            }
        } catch (GooglePlayUnavailable $e) {
            report($e);

            return;
        }

        $purchase->update(['acknowledged_at' => now()]);
    }

    private function ensureNotOwnedByAnother(User $user, ?StorePurchase $purchase): void
    {
        if ($purchase !== null && $purchase->user_id !== $user->id) {
            throw new PurchaseBelongsToAnotherAccount;
        }
    }
}
