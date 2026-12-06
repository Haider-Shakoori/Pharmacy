<?php

namespace App\Services\Licensing;

use InvalidArgumentException;

final readonly class DevicePublicKey
{
    public const ED25519 = 'ed25519';

    public const ECDSA_P256 = 'ecdsa-p256-sha256';

    private function __construct(
        public string $algorithm,
        public string $fingerprint,
        private string $material,
    ) {}

    public static function ed25519(string $rawPublicKey): self
    {
        if (strlen($rawPublicKey) !== 32) {
            throw new InvalidArgumentException('An Ed25519 public key must be exactly 32 bytes.');
        }

        return new self(self::ED25519, self::fingerprint(self::ED25519, $rawPublicKey), $rawPublicKey);
    }

    public static function ecdsaP256(string $publicKeyPem): self
    {
        $pem = trim($publicKeyPem);
        if (strlen($pem) > 1024
            || preg_match('/\A-----BEGIN PUBLIC KEY-----\r?\n[A-Za-z0-9+\/=\r\n]+\r?\n-----END PUBLIC KEY-----\z/', $pem) !== 1) {
            throw new InvalidArgumentException('A single P-256 public key in SPKI PEM format is required.');
        }

        $key = openssl_pkey_get_public($pem);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_EC
            || ($details['ec']['curve_oid'] ?? '') !== '1.2.840.10045.3.1.7') {
            throw new InvalidArgumentException('Only the P-256 curve is supported by this device proof algorithm.');
        }

        $canonical = $details['key'];

        return new self(self::ECDSA_P256, self::fingerprint(self::ECDSA_P256, $canonical), $canonical);
    }

    public static function fromTransport(string $algorithm, string $material): self
    {
        if ($algorithm === self::ECDSA_P256) {
            return self::ecdsaP256($material);
        }
        if ($algorithm !== self::ED25519 || strlen($material) !== 44) {
            throw new InvalidArgumentException('Unsupported device public key.');
        }
        $decoded = base64_decode($material, true);
        if ($decoded === false || base64_encode($decoded) !== $material) {
            throw new InvalidArgumentException('Invalid device public key encoding.');
        }

        return self::ed25519($decoded);
    }

    public function transportMaterial(): string
    {
        return $this->algorithm === self::ED25519 ? base64_encode($this->material) : $this->material;
    }

    public function verifies(string $payload, string $rawSignature): bool
    {
        return match ($this->algorithm) {
            self::ED25519 => strlen($rawSignature) === 64
                && sodium_crypto_sign_verify_detached($rawSignature, $payload, $this->material),
            self::ECDSA_P256 => strlen($rawSignature) >= 8 && strlen($rawSignature) <= 72
                && openssl_verify($payload, $rawSignature, $this->material, OPENSSL_ALGO_SHA256) === 1,
            default => false,
        };
    }

    private static function fingerprint(string $algorithm, string $material): string
    {
        return hash('sha256', $algorithm."\0".$material);
    }
}
