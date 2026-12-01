<?php

namespace App\Billing\AppStore;

use App\Billing\Plan;
use Carbon\CarbonImmutable;

/**
 * A verified StoreKit 2 transaction (`JWSTransactionDecodedPayload`) for a product Plain Week sells.
 */
final readonly class AppStoreTransaction
{
    public function __construct(
        public string $transactionId,
        public string $originalTransactionId,
        public string $productId,
        public Plan $plan,
        public string $environment,
        public CarbonImmutable $purchasedAt,
        /** Null for lifetime. */
        public ?CarbonImmutable $expiresAt,
        public ?CarbonImmutable $revokedAt,
        public ?int $revocationReason,
        public CarbonImmutable $signedAt,
    ) {}
}
