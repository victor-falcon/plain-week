<?php

namespace Tests\Support;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;

/**
 * A certificate chain made like Apple's (root, WWDR-like intermediate, App Store signing leaf, all P-256) that signs
 * JWS the way the App Store does. `install()` trusts its root instead of the bundled Apple root.
 */
final class FakeAppStore
{
    private const string INTERMEDIATE_OID = '1.2.840.113635.100.6.2.1';

    private const string LEAF_OID = '1.2.840.113635.100.6.11.1';

    public OpenSSLCertificate $root;

    public OpenSSLCertificate $intermediate;

    public OpenSSLCertificate $leaf;

    private OpenSSLAsymmetricKey $leafKey;

    private string $rootPath;

    /**
     * @param  array{intermediateOid?: bool, leafOid?: bool, intermediateIsCa?: bool, leafDays?: int}  $options
     */
    public function __construct(array $options = [])
    {
        $config = (string) tempnam(sys_get_temp_dir(), 'appstore-openssl');
        $intermediateOid = ($options['intermediateOid'] ?? true) ? self::INTERMEDIATE_OID.' = ASN1:NULL' : '';
        $leafOid = ($options['leafOid'] ?? true) ? self::LEAF_OID.' = ASN1:NULL' : '';
        $intermediateCa = ($options['intermediateIsCa'] ?? true) ? 'TRUE' : 'FALSE';

        file_put_contents($config, <<<CNF
            [req]
            distinguished_name = dn
            [dn]
            [root]
            basicConstraints = critical,CA:TRUE
            keyUsage = critical,keyCertSign,cRLSign
            [intermediate]
            basicConstraints = critical,CA:{$intermediateCa}
            keyUsage = critical,keyCertSign,cRLSign
            {$intermediateOid}
            [leaf]
            basicConstraints = critical,CA:FALSE
            {$leafOid}
            CNF);

        $rootKey = self::key();
        $this->root = self::issue(['CN' => 'Test Apple Root'], $rootKey, null, $rootKey, 'root', $config, 3650);
        $intermediateKey = self::key();
        $this->intermediate = self::issue(['CN' => 'Test WWDR'], $intermediateKey, $this->root, $rootKey, 'intermediate', $config, 3650);
        $this->leafKey = self::key();
        $this->leaf = self::issue(['CN' => 'Test App Store'], $this->leafKey, $this->intermediate, $intermediateKey, 'leaf', $config, $options['leafDays'] ?? 365);

        unlink($config);

        $this->rootPath = (string) tempnam(sys_get_temp_dir(), 'appstore-root');
        openssl_x509_export_to_file($this->root, $this->rootPath);
    }

    /**
     * Trusts this chain's root.
     */
    public function install(): self
    {
        config(['services.app_store.root_certificate' => $this->rootPath]);

        return $this;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<OpenSSLCertificate>|null  $chain  Defaults to leaf, intermediate, root.
     */
    public function sign(array $payload, ?array $chain = null, ?OpenSSLAsymmetricKey $key = null, string $alg = 'ES256'): string
    {
        $x5c = array_map(function (OpenSSLCertificate $certificate): string {
            openssl_x509_export($certificate, $pem);

            return preg_replace('/-----[A-Z ]+-----|\s/', '', $pem) ?? '';
        }, $chain ?? [$this->leaf, $this->intermediate, $this->root]);

        $input = self::base64Url((string) json_encode(['alg' => $alg, 'x5c' => $x5c]))
            .'.'.self::base64Url((string) json_encode(['signedDate' => self::ms(now()), ...$payload]));

        openssl_sign($input, $der, $key ?? $this->leafKey, OPENSSL_ALGO_SHA256);

        return $input.'.'.self::base64Url(self::rawSignature($der));
    }

    /**
     * A StoreKit 2 transaction (`JWSTransactionDecodedPayload`).
     *
     * @param  array<string, mixed>  $overrides
     */
    public function transaction(array $overrides = []): string
    {
        return $this->sign(self::transactionPayload($overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function transactionPayload(array $overrides = []): array
    {
        return [
            'transactionId' => '2000000000000001',
            'originalTransactionId' => '2000000000000001',
            'bundleId' => 'es.victorfalcon.plainweek',
            'productId' => 'plainweek_monthly',
            'type' => 'Auto-Renewable Subscription',
            'purchaseDate' => self::ms(now()->subDay()),
            'expiresDate' => self::ms(now()->addMonth()->subDay()),
            'environment' => 'Production',
            'inAppOwnershipType' => 'PURCHASED',
            ...$overrides,
        ];
    }

    /**
     * A lifetime (non-consumable) transaction.
     *
     * @param  array<string, mixed>  $overrides
     */
    public function lifetime(array $overrides = []): string
    {
        return $this->transaction([
            'transactionId' => '3000000000000001',
            'originalTransactionId' => '3000000000000001',
            'productId' => 'plainweek_lifetime',
            'type' => 'Non-Consumable',
            'expiresDate' => null,
            ...$overrides,
        ]);
    }

    /**
     * An App Store Server Notification v2 (`responseBodyV2DecodedPayload`).
     *
     * @param  array<string, mixed>  $transaction  Overrides of the transaction it carries.
     * @param  array<string, mixed>|null  $renewalInfo  The renewal info it carries, if any.
     */
    public function notification(string $type, ?string $subtype = null, array $transaction = [], ?array $renewalInfo = null): string
    {
        return $this->sign([
            'notificationType' => $type,
            'subtype' => $subtype,
            'notificationUUID' => 'b3f6b3a2-0000-4000-8000-000000000001',
            'version' => '2.0',
            'data' => array_filter([
                'bundleId' => 'es.victorfalcon.plainweek',
                'environment' => 'Production',
                'signedTransactionInfo' => $this->transaction($transaction),
                'signedRenewalInfo' => $renewalInfo === null ? null : $this->sign([
                    'originalTransactionId' => $transaction['originalTransactionId'] ?? '2000000000000001',
                    'autoRenewProductId' => 'plainweek_monthly',
                    'environment' => 'Production',
                    ...$renewalInfo,
                ]),
            ]),
        ]);
    }

    public static function ms(\DateTimeInterface $date): int
    {
        return (int) ($date->format('U') * 1000 + intdiv((int) $date->format('u'), 1000));
    }

    public static function key(): OpenSSLAsymmetricKey
    {
        return openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']) ?: throw new \RuntimeException('No EC key.');
    }

    /**
     * @param  array<string, string>  $subject
     */
    private static function issue(array $subject, OpenSSLAsymmetricKey $key, ?OpenSSLCertificate $issuer, OpenSSLAsymmetricKey $issuerKey, string $section, string $config, int $days): OpenSSLCertificate
    {
        $options = ['config' => $config, 'x509_extensions' => $section, 'digest_alg' => 'sha256'];
        $csr = openssl_csr_new($subject, $key, $options);

        return openssl_csr_sign($csr, $issuer, $issuerKey, $days, $options, random_int(1, PHP_INT_MAX)) ?: throw new \RuntimeException('Could not sign.');
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * DER `SEQUENCE { INTEGER r, INTEGER s }` to the JWS form, R and S as 32 bytes each.
     */
    private static function rawSignature(string $der): string
    {
        $offset = 2;
        $parts = [];

        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $parts[] = str_pad(ltrim(substr($der, $offset + 2, $length), "\0"), 32, "\0", STR_PAD_LEFT);
            $offset += 2 + $length;
        }

        return $parts[0].$parts[1];
    }
}
