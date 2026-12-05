<?php

namespace App\Services\Licensing;

final class ReleaseArtifactIntegrity
{
    /**
     * Verify only a complete, already-open local spool stream using an
     * independently authenticated manifest. Never fetch or run an artifact.
     *
     * @param  resource  $stream
     */
    public function matches(ReleaseManifest $manifest, $stream): bool
    {
        if (! is_resource($stream) || get_resource_type($stream) !== 'stream') {
            return false;
        }

        $meta = stream_get_meta_data($stream);
        $local = $meta['wrapper_type'] === 'plainfile'
            || ($meta['wrapper_type'] === 'PHP' && in_array($meta['uri'] ?? '', ['php://memory', 'php://temp'], true));
        if (! $local || ! $meta['seekable'] || fseek($stream, 0) !== 0) {
            return false;
        }

        $hash = hash_init('sha256');
        $read = hash_update_stream($hash, $stream, $manifest->byteSize + 1);
        $actual = hash_final($hash);

        return $read === $manifest->byteSize && hash_equals($manifest->sha256, $actual);
    }
}
