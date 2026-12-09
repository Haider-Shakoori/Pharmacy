<?php

namespace App\Services\Licensing;

use InvalidArgumentException;
use JsonException;

/**
 * Canonical structural policy only. Parsing does not make a manifest trusted.
 * Use SignedReleaseManifestVerifier for provenance and target pinning.
 */
final readonly class ReleaseManifest
{
    private const FIELDS = [
        'schema_version', 'product', 'platform', 'channel', 'version',
        'file_name', 'byte_size', 'sha256', 'download_url',
    ];

    private const EXTENSIONS = [
        'windows' => ['exe', 'msi'],
        'android' => ['apk', 'aab'],
        'ios' => ['ipa'],
    ];

    public const MAX_MANIFEST_BYTES = 16_384;

    public const MAX_ARTIFACT_BYTES = 536_870_912;

    private const DOWNLOAD_ORIGIN = 'https://downloads.darmaltoon.com';

    private function __construct(
        public string $platform,
        public string $channel,
        public string $version,
        public string $fileName,
        public int $byteSize,
        public string $sha256,
        public string $downloadUrl,
        public ?string $edition = null,
    ) {}

    public static function fromCanonicalJson(string $manifest): self
    {
        if (strlen($manifest) > self::MAX_MANIFEST_BYTES) {
            throw new InvalidArgumentException('Release manifest is too large.');
        }

        try {
            $data = json_decode($manifest, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Invalid release manifest JSON.', previous: $exception);
        }

        // Reject duplicate keys, alternate encodings, ordering and extra
        // data by comparing the exact bytes to the canonical re-encoding.
        $editionAware = is_array($data) && ($data['schema_version'] ?? null) === 2;
        $fields = $editionAware ? ['schema_version', 'product', 'platform', 'edition', ...array_slice(self::FIELDS, 3)] : self::FIELDS;
        if (! is_array($data) || array_keys($data) !== $fields
            || json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) !== $manifest
            || ! in_array($data['schema_version'], [1, 2], true) || $data['product'] !== 'darmaltoon') {
            throw new InvalidArgumentException('Unsupported or non-canonical release manifest.');
        }

        $platform = $data['platform'];
        $edition = $editionAware ? $data['edition'] : null;
        if ($editionAware && ($platform !== 'windows' || ! in_array($edition, ['legacy_offline', 'connected_online'], true))) {
            throw new InvalidArgumentException('Invalid Windows release edition.');
        }
        $channel = $data['channel'];
        $version = $data['version'];
        $file = $data['file_name'];

        if (! is_string($platform) || ! isset(self::EXTENSIONS[$platform])
            || ! is_string($channel) || ! in_array($channel, ['stable', 'beta', 'internal'], true)
            || ! is_string($version) || preg_match('/\A(?:0|[1-9][0-9]{0,8})\.(?:0|[1-9][0-9]{0,8})\.(?:0|[1-9][0-9]{0,8})\z/', $version) !== 1) {
            throw new InvalidArgumentException('Invalid release target or version.');
        }

        if (! is_string($file) || preg_match('/\Adarmaltoon-[a-z0-9]+(?:[._-][a-z0-9]+)*\z/', $file) !== 1
            || strlen($file) > 120 || ! in_array(pathinfo($file, PATHINFO_EXTENSION), self::EXTENSIONS[$platform], true)) {
            throw new InvalidArgumentException('Invalid release artifact name.');
        }

        if (! is_int($data['byte_size']) || $data['byte_size'] < 1 || $data['byte_size'] > self::MAX_ARTIFACT_BYTES
            || ! is_string($data['sha256']) || preg_match('/\A[a-f0-9]{64}\z/', $data['sha256']) !== 1) {
            throw new InvalidArgumentException('Invalid release artifact digest or size.');
        }

        // Compare the entire URL to the sole canonical destination. This
        // excludes any alternate scheme, port, credentials or parameters.
        $expectedUrl = self::DOWNLOAD_ORIGIN.'/releases/'.$platform.'/'.($editionAware ? $edition.'/' : '').$channel.'/'.$file;
        if ($data['download_url'] !== $expectedUrl) {
            throw new InvalidArgumentException('Untrusted release artifact URL.');
        }

        return new self($platform, $channel, $version, $file, $data['byte_size'], $data['sha256'], $expectedUrl, $edition);
    }
}
