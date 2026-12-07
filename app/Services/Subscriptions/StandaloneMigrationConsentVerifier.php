<?php

namespace App\Services\Subscriptions;

use App\Services\Licensing\DevicePublicKey;

/**
 * Verifies a local owner's device-signed assertion against independently
 * established server-side review context. Does not issue or consume challenges,
 * grant authority, register a customer decision or accept any operational data.
 */
final class StandaloneMigrationConsentVerifier
{
    public function matches(
        DevicePublicKey $enrolledKey,
        string $tenantId,
        string $subscriptionId,
        int $priorRevision,
        string $activationId,
        string $deviceId,
        string $databaseId,
        string $backupDigest,
        string $scopeDigest,
        string $sourceDigest,
        string $challengeId,
        bool $consent,
        int $challengeIssuedAt,
        int $challengeExpiresAt,
        int $now,
        string $payload,
        string $signatureBase64,
    ): bool {
        if ($enrolledKey->algorithm !== DevicePublicKey::ECDSA_P256
            || $priorRevision < 1 || $priorRevision >= 2147483647
            || $challengeIssuedAt < 1 || $challengeIssuedAt > $now
            || $challengeExpiresAt <= $now || $challengeExpiresAt - $challengeIssuedAt > 600
            || strlen($payload) > 2048 || strlen($signatureBase64) > 100) {
            return false;
        }
        foreach ([$tenantId, $subscriptionId, $activationId, $deviceId] as $id) {
            if (preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $id) !== 1) {
                return false;
            }
        }
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $databaseId) !== 1) {
            return false;
        }
        foreach ([$backupDigest, $scopeDigest, $sourceDigest, $challengeId] as $digest) {
            if (preg_match('/\A[0-9a-f]{64}\z/', $digest) !== 1) {
                return false;
            }
        }
        $lines = explode("\n", $payload);
        if (count($lines) !== 14 || preg_match('/\A[1-9][0-9]{0,11}\z/', $lines[13]) !== 1) {
            return false;
        }
        $issued = (int) $lines[13];
        if ($issued < $challengeIssuedAt || $issued > $now || $issued >= $challengeExpiresAt) {
            return false;
        }
        $expected = implode("\n", [
            'darmaltoon.standalone.migration-decision.v1',
            $tenantId, $subscriptionId, (string) $priorRevision, (string) ($priorRevision + 1),
            $activationId, $deviceId, $databaseId, $backupDigest, $scopeDigest, $sourceDigest,
            $challengeId, $consent ? 'consent' : 'withdraw', (string) $issued,
        ]);
        $raw = base64_decode($signatureBase64, true);

        return hash_equals($expected, $payload) && $raw !== false
            && base64_encode($raw) === $signatureBase64 && $enrolledKey->verifies($payload, $raw);
    }
}
