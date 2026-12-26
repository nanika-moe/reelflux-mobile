<?php

namespace App\Services\Ota;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use RuntimeException;

class OtaCryptoSigner
{
    public const string MESSAGE_VERSION = 'nativephp-ota-release-v2';

    private const string CURVE = 'prime256v1';

    /**
     * Generate an ECDSA P-256 key pair.
     *
     * The DER form is the SubjectPublicKeyInfo that CryptoKit's
     * `P256.Signing.PublicKey(derRepresentation:)` and Android's
     * `X509EncodedKeySpec` read.
     *
     * @return array{private_key_pem: string, public_key_pem: string, public_key_der_base64: string}
     */
    public function generateKeyPair(): array
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => self::CURVE,
        ]);

        if ($key === false || ! openssl_pkey_export($key, $privateKeyPem)) {
            throw new RuntimeException('OpenSSL could not generate a P-256 key pair: '.$this->openSslErrors());
        }

        $publicKeyPem = $this->publicKeyPem($key);

        return [
            'private_key_pem' => $privateKeyPem,
            'public_key_pem' => $publicKeyPem,
            'public_key_der_base64' => $this->pemToDerBase64($publicKeyPem),
        ];
    }

    /**
     * Derive the base64 DER public key that belongs to a private key.
     */
    public function publicKeyDerBase64(string $privateKeyPem): string
    {
        return $this->pemToDerBase64($this->publicKeyPem($this->loadPrivateKey($privateKeyPem)));
    }

    /**
     * Build the message that the release signature covers.
     *
     * Devices refuse a release that is older than their shell. The signature
     * covers the publication time, so an old release cannot get a newer date.
     */
    public function canonicalMessage(
        string $project,
        string $arc,
        string $fingerprint,
        string $algorithm,
        string $release,
        string $sha256,
        int $size,
        string $publishedAt,
    ): string {
        $fields = [$project, $arc, $fingerprint, $algorithm, $release, $sha256, $publishedAt];

        foreach ($fields as $field) {
            // A line break inside a field would let two different releases share one message.
            if ($field === '' || preg_match('/[\x00-\x1F\x7F]/', $field) === 1) {
                throw new InvalidArgumentException('Signed release fields must be non-empty and contain no control characters.');
            }
        }

        if (! $this->isUtcTimestamp($publishedAt)) {
            throw new InvalidArgumentException('The signed published_at must be an ISO-8601 UTC timestamp, such as 2026-12-26T00:00:00Z.');
        }

        return implode("\n", [
            self::MESSAGE_VERSION,
            $project,
            $arc,
            $fingerprint,
            $algorithm,
            $release,
            strtolower($sha256),
            (string) $size,
            $publishedAt,
        ]);
    }

    /**
     * Sign a message and return the base64 ASN.1 DER ECDSA signature.
     */
    public function sign(string $message, string $privateKeyPem): string
    {
        $signed = openssl_sign($message, $signature, $this->loadPrivateKey($privateKeyPem), OPENSSL_ALGO_SHA256);

        if (! $signed) {
            throw new RuntimeException('OpenSSL could not sign the release: '.$this->openSslErrors());
        }

        return base64_encode($signature);
    }

    /**
     * Determine whether a signature belongs to the message and the public key.
     */
    public function verify(string $signatureBase64, string $publicKeyDerBase64, string $message): bool
    {
        $signature = base64_decode($signatureBase64, true);
        $publicKeyDer = base64_decode($publicKeyDerBase64, true);

        if ($signature === false || $signature === '' || $publicKeyDer === false || $publicKeyDer === '') {
            return false;
        }

        $publicKey = openssl_pkey_get_public($this->derToPem($publicKeyDer));

        if ($publicKey === false || ! $this->isP256($publicKey)) {
            return false;
        }

        return openssl_verify($message, $signature, $publicKey, OPENSSL_ALGO_SHA256) === 1;
    }

    private function isUtcTimestamp(string $value): bool
    {
        $pattern = '/^(\d{4})-(\d{2})-(\d{2})T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?Z$/';

        return preg_match($pattern, $value, $matches) === 1
            && checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }

    private function loadPrivateKey(string $privateKeyPem): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_get_private($privateKeyPem);

        if ($key === false) {
            throw new InvalidArgumentException('The OTA private key is not a readable PEM private key.');
        }

        if (! $this->isP256($key)) {
            throw new InvalidArgumentException('The OTA private key must be an ECDSA P-256 (prime256v1) key.');
        }

        return $key;
    }

    private function isP256(OpenSSLAsymmetricKey $key): bool
    {
        $details = openssl_pkey_get_details($key);

        return is_array($details)
            && $details['type'] === OPENSSL_KEYTYPE_EC
            && ($details['ec']['curve_name'] ?? null) === self::CURVE;
    }

    private function publicKeyPem(OpenSSLAsymmetricKey $key): string
    {
        $details = openssl_pkey_get_details($key);

        if ($details === false) {
            throw new RuntimeException('OpenSSL could not read the public key: '.$this->openSslErrors());
        }

        return $details['key'];
    }

    private function pemToDerBase64(string $publicKeyPem): string
    {
        return (string) preg_replace('/-----[^-]+-----|\s+/', '', $publicKeyPem);
    }

    private function derToPem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode($der), 64, "\n")
            ."-----END PUBLIC KEY-----\n";
    }

    private function openSslErrors(): string
    {
        $errors = [];

        while (($error = openssl_error_string()) !== false) {
            $errors[] = $error;
        }

        return $errors === [] ? 'unknown error' : implode('; ', $errors);
    }
}
