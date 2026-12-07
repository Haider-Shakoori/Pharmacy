<?php

namespace Tests\Unit;

use App\Services\Subscriptions\MigrationPackage;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class MigrationPackageTest extends TestCase
{
    public function test_envelope_requires_exact_scope_recipient_and_authenticated_bytes(): void
    {
        $recipient = random_bytes(32);
        $public = sodium_crypto_scalarmult_base($recipient);
        $ephemeral = random_bytes(32);
        $salt = random_bytes(32);
        $nonce = random_bytes(12);
        $source = '{"synthetic":"fixture"}';
        $scope = str_repeat('a', 64);
        $digest = hash('sha256', $source);
        $header = [
            'format' => 'darmaltoon.migration-package.v1',
            'scope' => $scope, 'source_sha256' => $digest, 'size' => strlen($source),
            'recipient_sha256' => hash('sha256', $public),
            'ephemeral' => base64_encode(sodium_crypto_scalarmult_base($ephemeral)),
            'salt' => base64_encode($salt), 'nonce' => base64_encode($nonce),
        ];
        $key = hash_hkdf('sha256', sodium_crypto_scalarmult($ephemeral, $public), 32, $header['format'], $salt);
        $encrypted = openssl_encrypt($source, 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
            $nonce, $tag, implode("\n", $header), 16);
        $data = [...$header, 'ciphertext' => base64_encode($encrypted), 'tag' => base64_encode($tag)];
        $encode = fn (array $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        self::assertSame($source, MigrationPackage::open($encode($data), $recipient, $public, $scope, $digest));
        foreach ([
            array_replace($data, ['scope' => str_repeat('b', 64)]),
            array_replace($data, ['size' => 1]),
            array_replace($data, ['recipient_sha256' => str_repeat('b', 64)]),
            array_replace($data, ['tag' => base64_encode(str_repeat("\0", 16))]),
            array_replace($data, ['ciphertext' => base64_encode(str_repeat('x', strlen($source)))]),
        ] as $altered) {
            try {
                MigrationPackage::open($encode($altered), $recipient, $public, $scope, $digest);
                self::fail('Altered package accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        MigrationPackage::open($encode($data), random_bytes(32), $public, $scope, $digest);
    }
}
