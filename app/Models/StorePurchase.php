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
 * A purchase made in a native app's store and verified with it. See docs/saas.md, "Google Play".
 *
 * @property int $id
 * @property int $user_id
 * @property Store $store
 * @property string $product_id
 * @property string $purchase_token
 * @property string|null $order_id
 * @property StorePurchaseState $state
 * @property Carbon|null $expires_at
 * @property Carbon|null $acknowledged_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['store', 'product_id', 'purchase_token', 'order_id', 'state', 'expires_at', 'acknowledged_at'])]
#[Hidden(['purchase_token'])]
class StorePurchase extends Model
{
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
     * period that has not ended. Lifetime has no end.
     */
    public function grantsAccess(): bool
    {
        $plan = $this->plan();

        if ($plan === null || ! $this->state->grantsAccess()) {
            return false;
        }

        return ! $plan->isSubscription() || ($this->expires_at !== null && $this->expires_at->isFuture());
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
