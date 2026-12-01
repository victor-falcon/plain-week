<?php

namespace App\Billing\AppStore;

use App\Billing\Plan;
use Carbon\CarbonImmutable;

/**
 * Reads the JWS that Apple signs for the App Store: verifies each one (`VerifySignedPayload`) and checks it is for
 * this app (`services.app_store.bundle_id`), from Production (or the Sandbox while `services.app_store.sandbox` allows it),
 * and, for a transaction, about a product Plain Week sells with the matching product type.
 */
final readonly class AppStorePayloads
{
    public function __construct(private VerifySignedPayload $verify) {}

    /**
     * @throws InvalidSignedPayload
     */
    public function transaction(string $jws): AppStoreTransaction
    {
        $payload = ($this->verify)($jws);
        $this->checkApp($payload['bundleId'] ?? null, $payload['environment'] ?? null);

        $productId = self::string($payload, 'productId');
        $plan = Plan::fromStoreProductId($productId)
            ?? throw new InvalidSignedPayload("Unknown product [{$productId}].");

        $expectedType = $plan->isSubscription() ? 'Auto-Renewable Subscription' : 'Non-Consumable';

        if (($payload['type'] ?? null) !== $expectedType) {
            throw new InvalidSignedPayload("The product [{$productId}] is not a {$expectedType}.");
        }

        $expiresAt = self::date($payload, 'expiresDate');

        if ($plan->isSubscription() && $expiresAt === null) {
            throw new InvalidSignedPayload('The subscription transaction has no expiry.');
        }

        $reason = $payload['revocationReason'] ?? null;

        return new AppStoreTransaction(
            transactionId: self::string($payload, 'transactionId'),
            originalTransactionId: self::string($payload, 'originalTransactionId'),
            productId: $productId,
            plan: $plan,
            environment: (string) $payload['environment'],
            purchasedAt: self::date($payload, 'purchaseDate') ?? throw new InvalidSignedPayload('The transaction has no purchase date.'),
            expiresAt: $plan->isSubscription() ? $expiresAt : null,
            revokedAt: self::date($payload, 'revocationDate'),
            revocationReason: is_int($reason) ? $reason : null,
            signedAt: self::signedAt($payload),
        );
    }

    /**
     * Renewal info carries no bundle id; it comes inside a notification that does, or next to a transaction.
     *
     * @throws InvalidSignedPayload
     */
    public function renewalInfo(string $jws): AppStoreRenewalInfo
    {
        $payload = ($this->verify)($jws);

        self::checkEnvironment($payload['environment'] ?? null);

        return new AppStoreRenewalInfo(
            originalTransactionId: self::string($payload, 'originalTransactionId'),
            autoRenews: ($payload['autoRenewStatus'] ?? 1) === 1,
            gracePeriodExpiresAt: self::date($payload, 'gracePeriodExpiresDate'),
            signedAt: self::signedAt($payload),
        );
    }

    /**
     * @throws InvalidSignedPayload
     */
    public function notification(string $signedPayload): AppStoreNotification
    {
        $payload = ($this->verify)($signedPayload);
        self::string($payload, 'notificationType');
        $data = $payload['data'] ?? null;

        // A few types (e.g. a summary of a renewal-date extension) carry `summary` instead of `data`: nothing to apply.
        if (! is_array($data)) {
            return new AppStoreNotification(null, null);
        }

        $this->checkApp($data['bundleId'] ?? null, $data['environment'] ?? null);

        $transaction = is_string($data['signedTransactionInfo'] ?? null) ? $this->transaction($data['signedTransactionInfo']) : null;
        $renewalInfo = is_string($data['signedRenewalInfo'] ?? null) ? $this->renewalInfo($data['signedRenewalInfo']) : null;

        return new AppStoreNotification($transaction, $renewalInfo);
    }

    private function checkApp(mixed $bundleId, mixed $environment): void
    {
        if ($bundleId !== config('services.app_store.bundle_id')) {
            throw new InvalidSignedPayload('The payload is for another app.');
        }

        self::checkEnvironment($environment);
    }

    private static function checkEnvironment(mixed $environment): void
    {
        $allowed = config('services.app_store.sandbox') ? ['Production', 'Sandbox'] : ['Production'];

        if (! in_array($environment, $allowed, true)) {
            throw new InvalidSignedPayload('The payload is from an environment that is not accepted.');
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function string(array $payload, string $key): string
    {
        return self::optionalString($payload, $key) ?? throw new InvalidSignedPayload("The payload has no {$key}.");
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function optionalString(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Apple's dates are milliseconds since the epoch.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function date(array $payload, string $key): ?CarbonImmutable
    {
        $value = $payload[$key] ?? null;

        return is_int($value) ? CarbonImmutable::createFromTimestampMs($value) : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function signedAt(array $payload): CarbonImmutable
    {
        return self::date($payload, 'signedDate') ?? throw new InvalidSignedPayload('The payload has no signing date.');
    }
}
