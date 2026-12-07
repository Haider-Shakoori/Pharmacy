<?php

namespace App\Services\Subscriptions;

use InvalidArgumentException;
use JsonException;
use SodiumException;

/** Offline envelope verification only; no network, tenant write or transfer grant. */
final class MigrationPackage
{
    public const MAX_SOURCE_BYTES = 32 * 1024 * 1024;

    private const DOMAIN = 'darmaltoon.migration-package.v1';

    /**
     * The expected scope, recipient public key and exact source digest MUST
     * originate from an independently approved migration review. The private
     * key belongs to an isolated receiver, never to an API request or tenant.
     */
    public static function open(string $envelope, string $recipientSecret, string $recipientPublic,
        string $scope, string $sourceDigest): string
    {
        if (strlen($recipientSecret) !== 32 || strlen($recipientPublic) !== 32
            || strlen($envelope) > 46 * 1024 * 1024
            || ! self::digest($scope) || ! self::digest($sourceDigest)
            || ! hash_equals(sodium_crypto_scalarmult_base($recipientSecret), $recipientPublic)) {
            throw self::invalid();
        }
        try {
            $data = json_decode($envelope, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::invalid();
        }
        if (! is_array($data) || array_keys($data) !== [
            'format', 'scope', 'source_sha256', 'size', 'recipient_sha256',
            'ephemeral', 'salt', 'nonce', 'ciphertext', 'tag',
        ] || $data['format'] !== self::DOMAIN || $data['scope'] !== $scope
            || $data['source_sha256'] !== $sourceDigest
            || $data['recipient_sha256'] !== hash('sha256', $recipientPublic)
            || ! is_int($data['size']) || $data['size'] < 1 || $data['size'] > self::MAX_SOURCE_BYTES) {
            throw self::invalid();
        }
        // Reject duplicate properties and alternate encodings.
        if (! hash_equals(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $envelope)) {
            throw self::invalid();
        }
        $ephemeral = self::decode($data['ephemeral'], 32);
        $salt = self::decode($data['salt'], 32);
        $nonce = self::decode($data['nonce'], 12);
        $ciphertext = self::decode($data['ciphertext'], $data['size']);
        $tag = self::decode($data['tag'], 16);
        $aad = implode("\n", [
            self::DOMAIN, $scope, $sourceDigest, (string) $data['size'],
            $data['recipient_sha256'], $data['ephemeral'], $data['salt'], $data['nonce'],
        ]);
        $shared = null;
        $key = null;
        try {
            $shared = sodium_crypto_scalarmult($recipientSecret, $ephemeral);
            $key = hash_hkdf('sha256', $shared, 32, self::DOMAIN, $salt);
            $clear = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $aad);
            if ($clear === false || strlen($clear) !== $data['size'] || ! hash_equals($sourceDigest, hash('sha256', $clear))) {
                throw self::invalid();
            }

            return $clear;
        } catch (SodiumException) {
            throw self::invalid();
        } finally {
            if (is_string($shared)) {
                sodium_memzero($shared);
            }
            if (is_string($key)) {
                sodium_memzero($key);
            }
        }
    }

    private static function digest(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{64}\z/', $value) === 1;
    }

    private static function decode(mixed $value, int $length): string
    {
        if (! is_string($value) || strlen($value) !== 4 * (int) ceil($length / 3)) {
            throw self::invalid();
        }
        $raw = base64_decode($value, true);
        if ($raw === false || strlen($raw) !== $length || base64_encode($raw) !== $value) {
            throw self::invalid();
        }

        return $raw;
    }

    private static function invalid(): InvalidArgumentException
    {
        return new InvalidArgumentException('Migration package verification failed.');
    }
}
