<?php

namespace Tests\Unit\Licensing;

use App\Services\Licensing\ReleasePublicSignature;
use App\Services\Licensing\SignedReleaseManifestVerifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class WindowsEditionReleaseManifestTest extends TestCase
{
    public function test_edition_bound_signature_rejects_legacy_and_cross_edition_targets(): void
    {
        $keys = sodium_crypto_sign_keypair();
        $verifier = new SignedReleaseManifestVerifier(new ReleasePublicSignature, sodium_crypto_sign_publickey($keys));
        $manifest = json_encode([
            'schema_version' => 2, 'product' => 'darmaltoon', 'platform' => 'windows', 'edition' => 'connected_online',
            'channel' => 'stable', 'version' => '2.0.0', 'file_name' => 'darmaltoon-connected.exe',
            'byte_size' => 12, 'sha256' => str_repeat('a', 64),
            'download_url' => 'https://downloads.darmaltoon.com/releases/windows/connected_online/stable/darmaltoon-connected.exe',
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $signature = sodium_crypto_sign_detached("darmaltoon:release-manifest:v2\0".$manifest, sodium_crypto_sign_secretkey($keys));
        self::assertSame('connected_online', $verifier->verify($manifest, $signature, 'windows', 'stable', '2.0.0', 'connected_online')->edition);
        foreach ([null, 'legacy_offline'] as $edition) {
            try {
                $verifier->verify($manifest, $signature, 'windows', 'stable', '2.0.0', $edition);
                self::fail('Wrong release edition was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $verifier->verify(str_replace('connected_online/stable/', 'legacy_offline/stable/', $manifest), $signature, 'windows', 'stable', '2.0.0', 'connected_online');
    }
}
