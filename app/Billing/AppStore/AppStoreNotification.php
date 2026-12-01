<?php

namespace App\Billing\AppStore;

/**
 * A verified App Store Server Notification v2 (`responseBodyV2DecodedPayload`), with its transaction and renewal
 * info verified too when it carries them.
 */
final readonly class AppStoreNotification
{
    public function __construct(
        public ?AppStoreTransaction $transaction,
        public ?AppStoreRenewalInfo $renewalInfo,
    ) {}
}
