<?php

namespace Tests\Unit;

use App\Services\Subscriptions\EncryptedMigrationRehearsal;
use App\Services\Subscriptions\StandaloneMigrationStagingImport;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class EncryptedMigrationRehearsalTest extends TestCase
{
    public function test_authenticated_source_is_reconciled_but_never_restored_or_authorized(): void
    {
        $database = '11111111-1111-4111-8111-111111111111';
        $backup = str_repeat('a', 64);
        $scope = str_repeat('b', 64);
        $source = json_encode([
            'schema' => 'darmaltoon.standalone-source.v1',
            'tenant_id' => 'tenant-a', 'subscription_id' => 'subscription-a',
            'revision' => 1, 'database_id' => $database,
            'backup_sha256' => $backup, 'source_migration' => 'fixture',
            'tables' => array_fill_keys(StandaloneMigrationStagingImport::TABLES, []),
        ], JSON_THROW_ON_ERROR);
        $recipient = random_bytes(32);
        $public = sodium_crypto_scalarmult_base($recipient);
        $ephemeral = random_bytes(32);
        $salt = random_bytes(32);
        $nonce = random_bytes(12);
        $digest = hash('sha256', $source);
        $header = [
            'format' => 'darmaltoon.migration-package.v1',
            'scope' => $scope, 'source_sha256' => $digest, 'size' => strlen($source),
            'recipient_sha256' => hash('sha256', $public),
            'ephemeral' => base64_encode(sodium_crypto_scalarmult_base($ephemeral)),
            'salt' => base64_encode($salt), 'nonce' => base64_encode($nonce),
        ];
        $key = hash_hkdf('sha256', sodium_crypto_scalarmult($ephemeral, $public), 32, $header['format'], $salt);
        $encrypted = openssl_encrypt($source, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, implode("\n", $header), 16);
        $envelope = json_encode([...$header, 'ciphertext' => base64_encode($encrypted), 'tag' => base64_encode($tag)],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $rehearsal = new EncryptedMigrationRehearsal(new StandaloneMigrationStagingImport);
        $result = $rehearsal->rehearse($envelope, $recipient, $public, $scope, $digest,
            'tenant-a', 'subscription-a', 1, $database, $backup);
        self::assertTrue($result['encrypted_package_verified']);
        self::assertTrue($result['source_stage_matches']);
        self::assertSame(hash('sha256', $envelope), $result['package_sha256']);
        self::assertFalse($result['target_restored']);
        self::assertFalse($result['publication_authorized']);
        self::assertFalse($result['transfer_authorized']);
        $this->expectException(InvalidArgumentException::class);
        $rehearsal->rehearse($envelope, $recipient, $public, $scope, $digest,
            'tenant-b', 'subscription-a', 1, $database, $backup);
    }
}
