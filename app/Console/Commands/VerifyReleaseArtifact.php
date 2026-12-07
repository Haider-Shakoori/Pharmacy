<?php

namespace App\Console\Commands;

use App\Services\Licensing\ReleaseArtifactIntegrity;
use App\Services\Licensing\ReleaseManifest;
use App\Services\Licensing\ReleasePublicSignature;
use App\Services\Licensing\ReleaseVersionPolicy;
use App\Services\Licensing\SignedReleaseManifestVerifier;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** Offline release verification; no installation, publication, or signing. */
final class VerifyReleaseArtifact extends Command
{
    protected $signature = 'release:verify {manifest} {signature} {artifact}
        {--platform=} {--channel=} {--release-version=} {--minimum-version=}
        {--known-version=} {--known-digest=}';

    protected $description = 'Verify an approved signed Darmaltoon release and local artifact';

    public function handle(): int
    {
        try {
            $encodedKey = config('release_integrity.public_key');
            $key = is_string($encodedKey) ? base64_decode($encodedKey, true) : false;
            if ($key === false || strlen($key) !== 32 || base64_encode($key) !== $encodedKey) {
                throw new InvalidArgumentException('No canonical trusted release public key is configured.');
            }

            $manifestBytes = $this->readLocal((string) $this->argument('manifest'), ReleaseManifest::MAX_MANIFEST_BYTES);
            $signature = $this->readLocal((string) $this->argument('signature'), 64);
            $manifest = (new SignedReleaseManifestVerifier(new ReleasePublicSignature, $key))->verify(
                $manifestBytes, $signature, (string) $this->option('platform'),
                (string) $this->option('channel'), (string) $this->option('release-version'),
            );
            (new ReleaseVersionPolicy)->assertAllowed($manifest, (string) $this->option('minimum-version'),
                $this->option('known-version'), $this->option('known-digest'));

            $path = (string) $this->argument('artifact');
            if (basename($path) !== $manifest->fileName) {
                throw new InvalidArgumentException('Artifact filename differs from signed manifest.');
            }
            $stream = $this->openLocal($path);
            try {
                if (! (new ReleaseArtifactIntegrity)->matches($manifest, $stream)) {
                    throw new InvalidArgumentException('Artifact length or digest differs from signed manifest.');
                }
            } finally {
                fclose($stream);
            }
            $this->info('Release manifest and local artifact verified: '.$manifest->platform.' '.$manifest->channel.' '.$manifest->version);

            return self::SUCCESS;
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /** @return resource */
    private function openLocal(string $path)
    {
        if ($path === '' || str_contains($path, '://') || is_link($path) || ! is_file($path)) {
            throw new InvalidArgumentException('A regular local release file is required.');
        }
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new InvalidArgumentException('Unable to open release file.');
        }
        $stat = fstat($stream);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            fclose($stream);
            throw new InvalidArgumentException('Release file is not a regular file.');
        }

        return $stream;
    }

    private function readLocal(string $path, int $maximum): string
    {
        $stream = $this->openLocal($path);
        try {
            $content = stream_get_contents($stream, $maximum + 1);
            if ($content === false || strlen($content) > $maximum) {
                throw new InvalidArgumentException('Release metadata is unreadable or exceeds its size limit.');
            }

            return $content;
        } finally {
            fclose($stream);
        }
    }
}
