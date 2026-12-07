<?php

namespace App\Services\Licensing;

use InvalidArgumentException;

final readonly class DeviceKeyChallenge
{
    public const VERSION = 1;

    public const MAX_TTL_SECONDS = 180;

    private const DOMAIN = 'darmaltoon.device-proof';

    private function __construct(
        public DeviceProofContext $context,
        public string $id,
        public string $nonce,
        public string $keyAlgorithm,
        public string $keyFingerprint,
        public int $issuedAt,
        public int $expiresAt,
    ) {}

    public static function issue(
        DeviceProofContext $context,
        DevicePublicKey $key,
        int $now,
        int $ttlSeconds = 90,
    ): self {
        if ($now < 1 || $ttlSeconds < 1 || $ttlSeconds > self::MAX_TTL_SECONDS || $now > PHP_INT_MAX - $ttlSeconds) {
            throw new InvalidArgumentException('The device challenge lifetime is invalid.');
        }

        return new self(
            $context,
            self::base64Url(random_bytes(16)),
            self::base64Url(random_bytes(32)),
            $key->algorithm,
            $key->fingerprint,
            $now,
            $now + $ttlSeconds,
        );
    }

    /**
     * Rehydrate only from the server's trusted persisted challenge record.
     */
    public static function fromStorage(
        DeviceProofContext $context,
        int $version,
        string $id,
        string $nonce,
        string $keyAlgorithm,
        string $keyFingerprint,
        int $issuedAt,
        int $expiresAt,
    ): self {
        if ($version !== self::VERSION || ! self::validBase64Url($id, 16) || ! self::validBase64Url($nonce, 32)
            || ! in_array($keyAlgorithm, [DevicePublicKey::ED25519, DevicePublicKey::ECDSA_P256], true)
            || preg_match('/\A[0-9a-f]{64}\z/', $keyFingerprint) !== 1
            || $issuedAt < 1 || $expiresAt <= $issuedAt || $expiresAt - $issuedAt > self::MAX_TTL_SECONDS) {
            throw new InvalidArgumentException('The persisted device challenge is invalid.');
        }

        return new self($context, $id, $nonce, $keyAlgorithm, $keyFingerprint, $issuedAt, $expiresAt);
    }

    public function signingPayload(): string
    {
        return json_encode([
            'domain' => self::DOMAIN,
            'v' => self::VERSION,
            'challenge_id' => $this->id,
            'nonce' => $this->nonce,
            ...$this->context->toArray(),
            'key_algorithm' => $this->keyAlgorithm,
            'key_fingerprint' => $this->keyFingerprint,
            'issued_at' => $this->issuedAt,
            'expires_at' => $this->expiresAt,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private static function validBase64Url(string $value, int $expectedBytes): bool
    {
        if (strlen($value) !== intdiv($expectedBytes * 8 + 5, 6) || preg_match('/\A[A-Za-z0-9_-]+\z/', $value) !== 1) {
            return false;
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded !== false && strlen($decoded) === $expectedBytes && self::base64Url($decoded) === $value;
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
