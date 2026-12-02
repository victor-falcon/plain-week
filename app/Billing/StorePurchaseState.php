<?php

namespace App\Billing;

/**
 * Where a store purchase stands, as the store last reported it.
 */
enum StorePurchaseState: string
{
    /** Paid and renewing (a subscription) or owned (lifetime). */
    case Active = 'active';

    /** Auto-renew turned off: still paid until `expires_at`. */
    case Canceled = 'canceled';

    /** A renewal payment failed and the store is retrying; access continues until `expires_at`. */
    case GracePeriod = 'grace_period';

    /** The payment is not complete yet (e.g. cash at a shop). */
    case Pending = 'pending';

    /** The store retries a failed renewal after the grace period, without access. */
    case OnHold = 'on_hold';

    case Paused = 'paused';

    case Expired = 'expired';

    /** Refunded or charged back. */
    case Revoked = 'revoked';

    /** Replaced by a newer purchase of the same subscription (an upgrade, downgrade or resubscribe). */
    case Replaced = 'replaced';

    /**
     * Whether the purchase gives access while its paid period (`expires_at`) has not ended.
     */
    public function grantsAccess(): bool
    {
        return in_array($this, [self::Active, self::Canceled, self::GracePeriod], true);
    }

    /**
     * Whether a subscription in this state will still charge again unless it is cancelled: running, retrying a failed
     * payment or paused. Not once auto-renew is off, nor when it ended, was replaced or is not paid yet.
     */
    public function renews(): bool
    {
        return in_array($this, [self::Active, self::GracePeriod, self::OnHold, self::Paused], true);
    }
}
