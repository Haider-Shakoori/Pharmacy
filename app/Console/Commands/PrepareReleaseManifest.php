<?php

namespace App\Console\Commands;

use App\Services\Licensing\ReleaseManifest;
use App\Services\Licensing\ReleaseVersionPolicy;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** Prepare canonical metadata from an already OS-signed artifact. No signing or publishing. */
final class PrepareReleaseManifest extends Command
{
    protected $signature = 'release:prepare {artifact} {output} {--platform=} {--channel=} {--release-version=}
        {--minimum-version=} {--known-version=} {--known-digest=}';

    protected $description = 'Prepare canonical release metadata for an independent offline signer';

    public function handle(): int
    {
        try {
            $path = (string) $this->argument('artifact');
            $output = (string) $this->argument('output');
            if ($path === '' || $output === '' || str_contains($path, '://') || str_contains($output, '://')
                || is_link($path) || ! is_file($path) || file_exists($output) || is_link($output)) {
                throw new InvalidArgumentException('Use a regular local artifact and a new local output file.');
            }
            $stream = @fopen($path, 'rb');
            if ($stream === false) {
                throw new InvalidArgumentException('Unable to open release artifact.');
            }
            try {
                $before = fstat($stream);
                if ($before === false || ($before['mode'] & 0170000) !== 0100000
                    || $before['size'] < 1 || $before['size'] > ReleaseManifest::MAX_ARTIFACT_BYTES) {
                    throw new InvalidArgumentException('Invalid release artifact size or type.');
                }
                $hash = hash_init('sha256');
                $size = hash_update_stream($hash, $stream, ReleaseManifest::MAX_ARTIFACT_BYTES + 1);
                $digest = hash_final($hash);
                $after = fstat($stream);
                if ($after === false || $size !== $before['size'] || $size !== $after['size']
                    || $before['mtime'] !== $after['mtime'] || $before['ctime'] !== $after['ctime']) {
                    throw new InvalidArgumentException('The artifact changed during manifest preparation.');
                }
            } finally {
                fclose($stream);
            }
            $platform = (string) $this->option('platform');
            $channel = (string) $this->option('channel');
            $version = (string) $this->option('release-version');
            $name = basename($path);
            $json = json_encode([
                'schema_version' => 1, 'product' => 'darmaltoon', 'platform' => $platform,
                'channel' => $channel, 'version' => $version, 'file_name' => $name,
                'byte_size' => $size, 'sha256' => $digest,
                'download_url' => 'https://downloads.darmaltoon.com/releases/'.$platform.'/'.$channel.'/'.$name,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $manifest = ReleaseManifest::fromCanonicalJson($json);
            (new ReleaseVersionPolicy)->assertAllowed($manifest, (string) $this->option('minimum-version'),
                $this->option('known-version'), $this->option('known-digest'));
            $target = @fopen($output, 'xb');
            if ($target === false) {
                throw new InvalidArgumentException('Unable to create a new manifest.');
            }
            try {
                if (fwrite($target, $json) !== strlen($json) || ! fflush($target)) {
                    throw new InvalidArgumentException('Manifest write failed; discard the incomplete output.');
                }
            } finally {
                fclose($target);
            }
            $this->info('Unsigned canonical manifest prepared. Independent OS-signature and release-signature verification are required.');

            return self::SUCCESS;
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
