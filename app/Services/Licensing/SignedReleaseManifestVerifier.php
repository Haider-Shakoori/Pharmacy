<?php

namespace App\Services\Licensing;

use InvalidArgumentException;

final readonly class SignedReleaseManifestVerifier
{
    private const DOMAIN = "darmaltoon:release-manifest:v1\0";

    /**
     * Key is a raw Ed25519 release public key from trusted application
     * configuration; never accept it from release metadata or a request.
     */
    public function __construct(
        private ReleasePublicSignature $signatures,
        private string $releasePublicKey,
    ) {}

    public function verify(
        string $canonicalJson,
        string $detachedSignature,
        string $expectedPlatform,
        string $expectedChannel,
        string $expectedVersion,
        ?string $expectedEdition = null,
    ): ReleaseManifest {
        $domain = $expectedEdition === null ? self::DOMAIN : "darmaltoon:release-manifest:v2\0";
        if (strlen($canonicalJson) > ReleaseManifest::MAX_MANIFEST_BYTES
            || ! $this->signatures->matches($domain.$canonicalJson, $detachedSignature, $this->releasePublicKey)) {
            throw new InvalidArgumentException('Release manifest signature verification failed.');
        }

        $manifest = ReleaseManifest::fromCanonicalJson($canonicalJson);
        if ($manifest->platform !== $expectedPlatform
            || $manifest->channel !== $expectedChannel || $manifest->version !== $expectedVersion
            || $manifest->edition !== $expectedEdition) {
            throw new InvalidArgumentException('Release manifest does not match the selected target.');
        }

        return $manifest;
    }
}
