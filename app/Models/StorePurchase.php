<?php

namespace App\Models;

use App\Billing\Plan;
use App\Billing\Store;
use App\Billing\StorePurchaseState;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A purchase made in a native app's store and verified with it. See docs/saas.md, "Google Play" and "App Store".
 * For the App Store, `purchase_token` is the original transaction id and `order_id` the newest transaction's id.
 *
 * @property int $id
 * @property int|null $user_id Null for an App Store purchase no account has claimed yet.
 * @property Store $store
 * @property string $product_id
 * @property string $purchase_token
 * @property string|null $order_id
 * @property StorePurchaseState $state
 * @property Carbon|null $expires_at
 * @property Carbon|null $acknowledged_at
 * @property string|null $environment App Store: `Production` or `Sandbox`.
 * @property Carbon|null $purchased_at App Store: when the newest transaction stored was bought.
 * @property int|null $signed_date App Store: Apple's `signedDate` (ms) of that transaction.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['store', 'product_id', 'purchase_token', 'order_id', 'state', 'expires_at', 'acknowledged_at'])]
#[Hidden(['purchase_token'])]
class StorePurchase extends Model
{
    /** Days a subscription in its grace period keeps access after `expires_at` (Google allows at most 30; Apple's are shorter). */
    private const int GRACE_PERIOD_DAYS = 30;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'store' => Store::class,
            'state' => StorePurchaseState::class,
            'expires_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'purchased_at' => 'datetime',
            'signed_date' => 'integer',
        ];
    }

    /**
     * The plan the product gives, or null for a product this server does not sell.
     */
    public function plan(): ?Plan
    {
        return Plan::fromStoreProductId($this->product_id);
    }

    /**
     * Whether it gives access now: a state that does (active, canceled, grace period) and, for a subscription, a paid
     * period that has not ended. Lifetime has no end. In its grace period a subscription's `expires_at` may already be
     * past: it keeps access until the store says it is on hold or expired, or at most 30 days after.
     */
    public function grantsAccess(): bool
    {
        $plan = $this->plan();

        if ($plan === null || ! $this->state->grantsAccess()) {
            return false;
        }

        if (! $plan->isSubscription()) {
            return true;
        }

        $end = $this->state === StorePurchaseState::GracePeriod ? $this->expires_at?->copy()->addDays(self::GRACE_PERIOD_DAYS) : $this->expires_at;

        return $end !== null && $end->isFuture();
    }

    /**
     * Whether it is a subscription that will charge again unless it is cancelled (`StorePurchaseState::renews()`).
     */
    public function renews(): bool
    {
        return $this->plan()?->isSubscription() === true && $this->state->renews();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
