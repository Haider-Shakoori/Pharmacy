<?php

namespace App\Services\Licensing;

use InvalidArgumentException;

/** Enforces an independently supplied minimum version and immutable same-version identity. */
final class ReleaseVersionPolicy
{
    public function assertAllowed(ReleaseManifest $manifest, string $minimumVersion, ?string $knownVersion = null, ?string $knownDigest = null): void
    {
        foreach ([$minimumVersion, ...($knownVersion === null ? [] : [$knownVersion])] as $version) {
            if (preg_match('/\A(?:0|[1-9][0-9]{0,8})\.(?:0|[1-9][0-9]{0,8})\.(?:0|[1-9][0-9]{0,8})\z/', $version) !== 1) {
                throw new InvalidArgumentException('A canonical trusted release version is required.');
            }
        }
        if (($knownVersion === null) !== ($knownDigest === null)
            || ($knownDigest !== null && preg_match('/\A[a-f0-9]{64}\z/', $knownDigest) !== 1)) {
            throw new InvalidArgumentException('Trusted release identity must include both version and digest.');
        }
        if (version_compare($manifest->version, $minimumVersion, '<')
            || ($knownVersion !== null && version_compare($manifest->version, $knownVersion, '<'))) {
            throw new InvalidArgumentException('Release rollback is not permitted.');
        }
        if ($knownVersion === $manifest->version && ! hash_equals($knownDigest, $manifest->sha256)) {
            throw new InvalidArgumentException('The same release version cannot identify a different artifact.');
        }
    }
}
