<?php

namespace App\Billing\AppStore;

use OpenSSLCertificate;
use RuntimeException;

/**
 * Verifies a JWS that Apple signs for the App Store (StoreKit 2 transactions and renewal info, App Store Server
 * Notifications v2) fully offline, the way Apple's App Store Server Library does, and returns its payload:
 *
 * - `alg` is ES256 and `x5c` holds exactly three certificates: leaf, intermediate and root;
 * - the root is the trusted Apple root (`services.app_store.root_certificate`, Apple Root CA - G3), byte for byte, and
 *   each certificate is signed by the next one;
 * - the intermediate is a CA with Apple's WWDR marker OID, the leaf has Apple's App Store receipt-signing OID;
 * - every certificate was valid when Apple signed the payload (its `signedDate`), which is not in the future;
 * - the signature over `header.payload` verifies with the leaf's P-256 key.
 *
 * The caller checks what the payload says (bundle id, environment, product).
 */
final class VerifySignedPayload
{
    /** Apple WWDR intermediate marker (Apple's library checks it). */
    private const string INTERMEDIATE_OID = '1.2.840.113635.100.6.2.1';

    /** App Store receipt-signing leaf marker. */
    private const string LEAF_OID = '1.2.840.113635.100.6.11.1';

    /** Seconds a `signedDate` may be ahead of this server's clock. */
    private const int CLOCK_SKEW = 300;

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidSignedPayload
     */
    public function __invoke(string $jws): array
    {
        $parts = explode('.', $jws);

        if (count($parts) !== 3) {
            throw new InvalidSignedPayload('Not a JWS.');
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;
        $header = self::json($encodedHeader);

        if (($header['alg'] ?? null) !== 'ES256') {
            throw new InvalidSignedPayload('The JWS is not signed with ES256.');
        }

        [$leaf, $intermediate, $root] = self::chain($header['x5c'] ?? null);
        $trustedRoot = self::trustedRoot();

        if (! self::sameCertificate($root, $trustedRoot)) {
            throw new InvalidSignedPayload('The certificate chain does not end in the Apple root.');
        }

        if (openssl_x509_verify($intermediate, $trustedRoot) !== 1 || openssl_x509_verify($leaf, $intermediate) !== 1) {
            throw new InvalidSignedPayload('The certificate chain does not verify.');
        }

        $intermediateInfo = self::parse($intermediate);
        $leafInfo = self::parse($leaf);

        if (! str_contains((string) ($intermediateInfo['extensions']['basicConstraints'] ?? ''), 'CA:TRUE')
            || ! array_key_exists(self::INTERMEDIATE_OID, $intermediateInfo['extensions'] ?? [])
            || ! array_key_exists(self::LEAF_OID, $leafInfo['extensions'] ?? [])) {
            throw new InvalidSignedPayload('The certificates are not App Store signing certificates.');
        }

        $key = openssl_pkey_get_public($leaf);
        $details = $key === false ? false : openssl_pkey_get_details($key);

        if ($key === false || $details === false || ($details['ec']['curve_name'] ?? null) !== 'prime256v1') {
            throw new InvalidSignedPayload('The signing key is not a P-256 key.');
        }

        $signature = self::base64UrlDecode($encodedSignature);

        if (strlen($signature) !== 64
            || openssl_verify("{$encodedHeader}.{$encodedPayload}", self::derSignature($signature), $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw new InvalidSignedPayload('The signature does not verify.');
        }

        $payload = self::json($encodedPayload);
        $signedAt = $payload['signedDate'] ?? null;

        if (! is_int($signedAt) || intdiv($signedAt, 1000) > now()->getTimestamp() + self::CLOCK_SKEW) {
            throw new InvalidSignedPayload('The payload has no valid signing date.');
        }

        foreach ([$leafInfo, $intermediateInfo, self::parse($trustedRoot)] as $info) {
            if (intdiv($signedAt, 1000) < ($info['validFrom_time_t'] ?? PHP_INT_MAX) || intdiv($signedAt, 1000) > ($info['validTo_time_t'] ?? 0)) {
                throw new InvalidSignedPayload('A certificate was not valid when the payload was signed.');
            }
        }

        return $payload;
    }

    /**
     * @return array{OpenSSLCertificate, OpenSSLCertificate, OpenSSLCertificate}
     */
    private static function chain(mixed $x5c): array
    {
        if (! is_array($x5c) || ! array_is_list($x5c) || count($x5c) !== 3) {
            throw new InvalidSignedPayload('The JWS has no three-certificate chain.');
        }

        $certificates = [];

        foreach ($x5c as $encoded) {
            $der = is_string($encoded) ? base64_decode($encoded, true) : false;
            $certificate = $der === false || $der === '' ? false : openssl_x509_read(self::pem($der));

            if ($certificate === false) {
                throw new InvalidSignedPayload('The JWS has an unreadable certificate.');
            }

            $certificates[] = $certificate;
        }

        return [$certificates[0], $certificates[1], $certificates[2]];
    }

    private static function trustedRoot(): OpenSSLCertificate
    {
        $path = (string) config('services.app_store.root_certificate');
        $contents = is_file($path) ? (string) file_get_contents($path) : '';
        $certificate = $contents === '' ? false : openssl_x509_read(str_contains($contents, '-----BEGIN') ? $contents : self::pem($contents));

        // The server's fault, not the payload's: a 500, never a refusal the client would act on.
        if ($certificate === false) {
            throw new RuntimeException("The Apple root certificate [{$path}] could not be read.");
        }

        return $certificate;
    }

    private static function sameCertificate(OpenSSLCertificate $a, OpenSSLCertificate $b): bool
    {
        return hash_equals((string) openssl_x509_fingerprint($b, 'sha256'), (string) openssl_x509_fingerprint($a, 'sha256'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function parse(OpenSSLCertificate $certificate): array
    {
        return openssl_x509_parse($certificate) ?: [];
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END CERTIFICATE-----\n";
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(string $encoded): array
    {
        $decoded = json_decode(self::base64UrlDecode($encoded), true);

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidSignedPayload('The JWS is not JSON.');
        }

        return $decoded;
    }

    private static function base64UrlDecode(string $encoded): string
    {
        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);

        if ($decoded === false) {
            throw new InvalidSignedPayload('The JWS is not base64url.');
        }

        return $decoded;
    }

    /**
     * A JWS carries an ECDSA signature as the raw R and S (32 bytes each); OpenSSL wants it DER-encoded.
     */
    private static function derSignature(string $raw): string
    {
        $integer = static function (string $bytes): string {
            $bytes = ltrim($bytes, "\0");

            if ($bytes === '' || ord($bytes[0]) > 0x7F) {
                $bytes = "\0".$bytes;
            }

            return "\x02".pack('C', strlen($bytes)).$bytes;
        };

        $sequence = $integer(substr($raw, 0, 32)).$integer(substr($raw, 32));

        return "\x30".pack('C', strlen($sequence)).$sequence;
    }
}
