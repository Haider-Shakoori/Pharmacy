<?php

namespace App\Services\Subscriptions;

/**
 * Explicit isolated receiver for the existing Windows source schema.
 * Caller must independently authorize the review, recipient and exact source.
 * This is not a public endpoint, tenant restoration, or a transfer grant.
 */
final readonly class EncryptedMigrationRehearsal
{
    public function __construct(private StandaloneMigrationStagingImport $staging) {}

    public function rehearse(string $envelope, string $recipientSecret, string $recipientPublic,
        string $scope, string $sourceDigest, string $tenantId, string $subscriptionId,
        int $revision, string $databaseId, string $backupDigest): array
    {
        $clear = MigrationPackage::open($envelope, $recipientSecret, $recipientPublic, $scope, $sourceDigest);
        try {
            $result = $this->staging->rehearse($clear, $sourceDigest, $tenantId, $subscriptionId,
                $revision, $databaseId, $backupDigest);

            return [
                ...$result,
                'scope_digest' => $scope,
                'encrypted_package_verified' => true,
                'package_sha256' => hash('sha256', $envelope),
                'recipient_sha256' => hash('sha256', $recipientPublic),
                'target_restored' => false,
                'publication_authorized' => false,
                'transfer_authorized' => false,
            ];
        } finally {
            sodium_memzero($clear);
        }
    }
}
