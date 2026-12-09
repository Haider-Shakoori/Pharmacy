<?php

namespace App\Services\Licensing;

use InvalidArgumentException;

/**
 * Offline publication helper. It accepts already-signed release metadata;
 * no signing key, web route, artifact upload or publication is performed.
 */
final readonly class ConnectedReleaseEnvelope
{
    public const RELATIVE_PATH = 'releases/windows/connected_online/stable/latest.json';

    public function __construct(private SignedReleaseManifestVerifier $verifier) {}

    public function encode(string $manifest, string $signature, string $expectedVersion): string
    {
        $this->verifier->verify($manifest, $signature, 'windows', 'stable', $expectedVersion, 'connected_online');

        $envelope = json_encode([
            'manifest' => base64_encode($manifest),
            'signature' => base64_encode($signature),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if (strlen($envelope) > 24_000) {
            throw new InvalidArgumentException('Release discovery envelope is too large.');
        }

        return $envelope;
    }
}
