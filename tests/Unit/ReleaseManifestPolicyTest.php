<?php

namespace Tests\Unit;

use App\Services\Licensing\ReleaseArtifactIntegrity;
use App\Services\Licensing\ReleaseManifest;
use App\Services\Licensing\ReleasePublicSignature;
use App\Services\Licensing\SignedReleaseManifestVerifier;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReleaseManifestPolicyTest extends TestCase
{
    // RFC 8032 §7.1, test vector 1 (empty message): public verification
    // material only. No signing key or test signer is present.
    private const VECTOR_PUBLIC = 'd75a980182b10ab7d54bfed3c964073a0ee172f3daa62325af021a68f707511a';

    private const VECTOR_SIGNATURE = 'e5564300c360ac729086e2cc806e828a84877f1eb8e5d974d873e065224901555fb8821590a33bacc61e39701cf9b46bd25bf5f0595bbe24655141438e7a100b';

    public function test_public_signature_primitive_accepts_public_vector_and_rejects_wrong_message(): void
    {
        if (! function_exists('sodium_crypto_sign_verify_detached')) {
            self::markTestSkipped('Sodium is required for Ed25519 verification.');
        }

        $primitive = new ReleasePublicSignature;
        $key = hex2bin(self::VECTOR_PUBLIC);
        $signature = hex2bin(self::VECTOR_SIGNATURE);
        self::assertTrue($primitive->matches('', $signature, $key));
        self::assertFalse($primitive->matches('not the signed message', $signature, $key));
    }

    public function test_signed_verifier_does_not_accept_unrelated_valid_signature(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Release manifest signature verification failed.');

        (new SignedReleaseManifestVerifier(new ReleasePublicSignature, hex2bin(self::VECTOR_PUBLIC)))->verify(
            self::manifest(), hex2bin(self::VECTOR_SIGNATURE), 'windows', 'stable', '2.0.5',
        );
    }

    public function test_schema_rejects_duplicate_fields_even_if_values_match(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ReleaseManifest::fromCanonicalJson(str_replace('"product":"darmaltoon"', '"product":"darmaltoon","product":"darmaltoon"', self::manifest()));
    }

    #[DataProvider('badMetadata')]
    public function test_schema_rejects_unsupported_and_untrusted_release_metadata(array $fields): void
    {
        $this->expectException(InvalidArgumentException::class);

        ReleaseManifest::fromCanonicalJson(self::manifest($fields));
    }

    public static function badMetadata(): iterable
    {
        yield 'product' => [['product' => 'another-product']];
        yield 'platform' => [['platform' => 'unsupported']];
        yield 'channel' => [['channel' => 'nightly']];
        yield 'version' => [['version' => '02.0.5']];
        yield 'extension' => [['file_name' => 'darmaltoon-2.0.5.apk']];
        yield 'size type' => [['byte_size' => '42']];
        yield 'empty size' => [['byte_size' => 0]];
        yield 'size cap' => [['byte_size' => ReleaseManifest::MAX_ARTIFACT_BYTES + 1]];
        yield 'digest' => [['sha256' => 'not-a-sha256']];
        yield 'not https' => [['download_url' => 'http://downloads.darmaltoon.com/releases/windows/stable/darmaltoon-2.0.5.exe']];
        yield 'alternate origin' => [['download_url' => 'https://example.test/releases/windows/stable/darmaltoon-2.0.5.exe']];
        yield 'URL not exact' => [['download_url' => 'https://downloads.darmaltoon.com/releases/windows/stable/darmaltoon-2.0.5.exe?source=other']];
    }

    public function test_exact_local_spool_matches_and_different_bytes_or_size_do_not(): void
    {
        $manifest = ReleaseManifest::fromCanonicalJson(self::manifest());
        $integrity = new ReleaseArtifactIntegrity;
        self::assertSame('2.0.5', $manifest->version);
        self::assertSame('windows', $manifest->platform);

        foreach (['demo' => true, 'wrong' => false, 'de' => false, 'demo-and-extra' => false, 'dEoM' => false] as $contents => $expected) {
            $stream = fopen('php://memory', 'w+b');

            try {
                fwrite($stream, $contents);
                self::assertSame($expected, $integrity->matches($manifest, $stream));
            } finally {
                fclose($stream);
            }
        }
    }

    private static function manifest(array $extra = []): string
    {
        return json_encode(array_replace([
            'schema_version' => 1,
            'product' => 'darmaltoon',
            'platform' => 'windows',
            'channel' => 'stable',
            'version' => '2.0.5',
            'file_name' => 'darmaltoon-2.0.5.exe',
            'byte_size' => 4,
            'sha256' => hash('sha256', 'demo'),
            'download_url' => 'https://downloads.darmaltoon.com/releases/windows/stable/darmaltoon-2.0.5.exe',
        ], $extra), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
