<?php

namespace App\Billing\AppStore;

use Carbon\CarbonImmutable;

/**
 * The verified renewal info of a subscription (`JWSRenewalInfoDecodedPayload`): only what access depends on.
 */
final readonly class AppStoreRenewalInfo
{
    public function __construct(
        public string $originalTransactionId,
        /** False once the user turned auto-renew off: still paid until the transaction's expiry. */
        public bool $autoRenews,
        /** Set while Apple retries a failed renewal and the user keeps access (billing grace period). */
        public ?CarbonImmutable $gracePeriodExpiresAt,
        public CarbonImmutable $signedAt,
    ) {}
}
