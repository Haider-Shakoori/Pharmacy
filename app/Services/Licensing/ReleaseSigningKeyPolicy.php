<?php

namespace App\Services\Licensing;

use InvalidArgumentException;

/** Trusted operator inputs only. Never derive authority from release metadata. */
final class ReleaseSigningKeyPolicy
{
    public function approvedKey(mixed $release, mixed $license, mixed $revoked): string
    {
        $key = $this->decode($release);
        $licenseKey = $this->decode($license);
        if (hash_equals($key, $licenseKey)) {
            throw new InvalidArgumentException('Release and licensing public keys must differ.');
        }
        if (! is_string($revoked) || strlen($revoked) > 16384) {
            throw new InvalidArgumentException('Invalid trusted release revocation list.');
        }
        $fingerprints = $revoked === '' ? [] : explode(',', $revoked);
        foreach ($fingerprints as $fingerprint) {
            if (preg_match('/\A[a-f0-9]{64}\z/', $fingerprint) !== 1) {
                throw new InvalidArgumentException('Invalid trusted release revocation list.');
            }
        }
        if (count(array_unique($fingerprints)) !== count($fingerprints)) {
            throw new InvalidArgumentException('Duplicate trusted release revocation entry.');
        }
        if (in_array(hash('sha256', $key), $fingerprints, true)) {
            throw new InvalidArgumentException('The configured release public key is revoked.');
        }

        return $key;
    }

    private function decode(mixed $value): string
    {
        $key = is_string($value) ? base64_decode($value, true) : false;
        if ($key === false || strlen($key) !== 32 || base64_encode($key) !== $value) {
            throw new InvalidArgumentException('Canonical independently approved public keys are required.');
        }

        return $key;
    }
}
