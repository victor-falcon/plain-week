<?php

namespace App\Billing\AppStore;

use App\Billing\Store;
use App\Billing\StorePurchaseState;
use App\Billing\WelcomeNewAccount;
use App\Models\StorePurchase;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * App Store purchases as entitlements (docs/saas.md#app-store), in `store_purchases` next to Google Play: links the
 * verified transactions the iOS app sends (after a purchase or a restore) to its account, and applies what server
 * notifications say (renewals, expirations, refunds, revocations). Nothing is asked to Apple: the signed transactions
 * carry the state.
 */
class AppStorePurchases
{
    public function __construct(private readonly WelcomeNewAccount $welcome) {}

    /**
     * Links the transactions to the account, all or none, and returns the purchases. A purchase already linked to
     * another account is refused while it still gives access: restoring on a device signed in to a second account
     * must not move (or share) the plan. One that no longer does (expired, refunded: a restore sends the whole
     * history) is skipped instead, so it never blocks the ones that matter. A purchase a notification told about first
     * is claimed with the state it recorded, so an older copy of the transaction (sent after a refund) can't undo it.
     *
     * @param  list<AppStoreTransaction>  $transactions
     * @return list<StorePurchase>
     *
     * @throws TransactionOwnedByAnotherAccount
     */
    public function claim(User $user, array $transactions): array
    {
        // Two requests of the same app racing (a purchase and a restore) may both insert: the loser runs again and
        // then finds the row.
        $purchases = retry(2, fn () => DB::transaction(function () use ($user, $transactions): array {
            $claimed = [];

            foreach ($transactions as $transaction) {
                $purchase = self::find($transaction->originalTransactionId);

                if ($purchase?->user_id !== null && $purchase->user_id !== $user->id) {
                    if (self::givesAccess($transaction)) {
                        throw new TransactionOwnedByAnotherAccount;
                    }

                    continue;
                }

                $purchase ??= self::newPurchase($transaction);
                $purchase->user_id = $user->id;
                self::applyTransaction($purchase, $transaction, null, fromApp: true);
                $purchase->save();

                $claimed[] = $purchase;
            }

            return $claimed;
        }), when: fn ($e) => $e instanceof UniqueConstraintViolationException);

        // The caller answers with the account: it must see the purchases just stored.
        $user->unsetRelation('storePurchases');
        ($this->welcome)($user);

        return $purchases;
    }

    /**
     * Applies a server notification to the purchase it is about. One no account has claimed yet is stored without an
     * account, for when the app sends it.
     */
    public function apply(AppStoreNotification $notification): void
    {
        $transaction = $notification->transaction;

        if ($transaction === null) {
            return;
        }

        $purchase = retry(2, fn () => DB::transaction(function () use ($transaction, $notification): StorePurchase {
            $purchase = self::find($transaction->originalTransactionId) ?? self::newPurchase($transaction);

            self::applyTransaction($purchase, $transaction, $notification->renewalInfo, fromApp: false);
            $purchase->save();

            return $purchase;
        }), when: fn ($e) => $e instanceof UniqueConstraintViolationException);

        if ($purchase->user !== null) {
            $purchase->user->unsetRelation('storePurchases');
            ($this->welcome)($purchase->user);
        }
    }

    /**
     * Locked until the database transaction ends: a notification and a claim (or two notifications) about the same
     * purchase apply one after the other, so the newest state always wins.
     */
    private static function find(string $originalTransactionId): ?StorePurchase
    {
        return StorePurchase::query()
            ->where('store', Store::AppStore)
            ->where('purchase_token', $originalTransactionId)
            ->lockForUpdate()
            ->first();
    }

    private static function newPurchase(AppStoreTransaction $transaction): StorePurchase
    {
        return (new StorePurchase)->forceFill([
            'store' => Store::AppStore,
            'purchase_token' => $transaction->originalTransactionId,
        ]);
    }

    /**
     * The newest state wins: a later transaction of the subscription (a renewal, an upgrade) replaces the stored one,
     * and the same transaction replaces it when Apple signed it later (refunded, refund reversed). An older copy (out
     * of order, cached on a device) changes nothing. Renewal info, which only notifications carry, refines the state:
     * auto-renew off (`canceled`) or a billing grace period (`grace_period`, access up to 30 days past the expiry,
     * until Apple sends the expiry).
     */
    private static function applyTransaction(StorePurchase $purchase, AppStoreTransaction $transaction, ?AppStoreRenewalInfo $renewalInfo, bool $fromApp): void
    {
        $signedDate = (int) $transaction->signedAt->getTimestampMs();

        if ($purchase->exists && $purchase->signed_date !== null) {
            $newer = $transaction->transactionId === $purchase->order_id
                ? $signedDate >= $purchase->signed_date
                : $purchase->purchased_at === null || $transaction->purchasedAt->greaterThan($purchase->purchased_at);

            if (! $newer) {
                return;
            }
        }

        $state = self::state($transaction, $renewalInfo);

        // The app's copy carries no renewal info: for the same transaction it keeps what a notification said about the
        // renewal (auto-renew off, a grace period that has not ended).
        if ($fromApp && $purchase->order_id === $transaction->transactionId) {
            $state = match (true) {
                $state === StorePurchaseState::Expired && $purchase->state === StorePurchaseState::GracePeriod => StorePurchaseState::GracePeriod,
                $state === StorePurchaseState::Active && $purchase->state === StorePurchaseState::Canceled => StorePurchaseState::Canceled,
                default => $state,
            };
        }

        $purchase->forceFill([
            'product_id' => $transaction->productId,
            'order_id' => $transaction->transactionId,
            'state' => $state,
            'expires_at' => $transaction->expiresAt,
            'environment' => $transaction->environment,
            'purchased_at' => $transaction->purchasedAt,
            'signed_date' => $signedDate,
        ]);
    }

    private static function state(AppStoreTransaction $transaction, ?AppStoreRenewalInfo $renewalInfo): StorePurchaseState
    {
        if ($transaction->revokedAt !== null) {
            return StorePurchaseState::Revoked;
        }

        if ($transaction->expiresAt === null) {
            return StorePurchaseState::Active;
        }

        $renewalInfo = $renewalInfo?->originalTransactionId === $transaction->originalTransactionId ? $renewalInfo : null;

        if ($transaction->expiresAt->isPast()) {
            return $renewalInfo?->gracePeriodExpiresAt?->isFuture() === true ? StorePurchaseState::GracePeriod : StorePurchaseState::Expired;
        }

        return $renewalInfo?->autoRenews === false ? StorePurchaseState::Canceled : StorePurchaseState::Active;
    }

    private static function givesAccess(AppStoreTransaction $transaction): bool
    {
        return $transaction->revokedAt === null
            && ($transaction->expiresAt === null || $transaction->expiresAt->isFuture());
    }
}
