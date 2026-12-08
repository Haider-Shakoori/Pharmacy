<?php

declare(strict_types=1);

// Run only on an isolated signing workstation. The raw 64-byte Ed25519
// secret key is read from redirected stdin, never from arguments or env.
// Never use the licensing key. The public key is independently approved.
require_once __DIR__.'/../../app/Services/Licensing/ReleaseManifest.php';
require_once __DIR__.'/../../app/Services/Licensing/ReleaseArtifactIntegrity.php';
require_once __DIR__.'/../../app/Services/Licensing/ReleaseVersionPolicy.php';
require_once __DIR__.'/../../app/Services/Licensing/ReleaseSigningKeyPolicy.php';

use App\Services\Licensing\ReleaseArtifactIntegrity;
use App\Services\Licensing\ReleaseManifest;
use App\Services\Licensing\ReleaseSigningKeyPolicy;
use App\Services\Licensing\ReleaseVersionPolicy;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

if ($argc !== 11 || ! extension_loaded('sodium')) {
    fwrite(STDERR, "Usage: php sign-manifest.php manifest.json artifact manifest.sig approved-public-key-base64 platform channel approved-version minimum-version approved-license-public-key-base64 revoked-fingerprints-or-empty < protected-secret-key\n");
    exit(1);
}
[, $manifestPath, $artifactPath, $signaturePath, $publicKeyText, $platform, $channel, $approvedVersion, $minimumVersion, $licensePublicKeyText, $revokedFingerprints] = $argv;
$secret = null;
$status = 0;
try {
    foreach ([$manifestPath, $artifactPath] as $path) {
        if (str_contains($path, '://') || is_link($path) || ! is_file($path)) {
            throw new InvalidArgumentException('A regular local input file is required.');
        }
    }
    if (str_contains($signaturePath, '://') || file_exists($signaturePath) || is_link($signaturePath)) {
        throw new InvalidArgumentException('Use a new local signature file.');
    }
    $json = file_get_contents($manifestPath, false, null, 0, ReleaseManifest::MAX_MANIFEST_BYTES + 1);
    if ($json === false) {
        throw new InvalidArgumentException('Manifest is unreadable.');
    }
    $manifest = ReleaseManifest::fromCanonicalJson($json);
    if ($manifest->platform !== $platform || $manifest->channel !== $channel || $manifest->version !== $approvedVersion || basename($artifactPath) !== $manifest->fileName) {
        throw new InvalidArgumentException('Manifest differs from the approved artifact target.');
    }
    (new ReleaseVersionPolicy)->assertAllowed($manifest, $minimumVersion);
    $artifact = fopen($artifactPath, 'rb');
    if ($artifact === false) {
        throw new InvalidArgumentException('Artifact is unreadable.');
    }
    try {
        if (! (new ReleaseArtifactIntegrity)->matches($manifest, $artifact)) {
            throw new InvalidArgumentException('Artifact differs from canonical manifest.');
        }
    } finally {
        fclose($artifact);
    }

    $public = (new ReleaseSigningKeyPolicy)->approvedKey($publicKeyText, $licensePublicKeyText, $revokedFingerprints);
    if (function_exists('stream_isatty') && stream_isatty(STDIN)) {
        throw new InvalidArgumentException('Redirect the protected binary secret key; do not enter it interactively.');
    }
    $secret = stream_get_contents(STDIN, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES + 1);
    if (! is_string($secret) || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES
        || ! hash_equals($public, sodium_crypto_sign_publickey_from_secretkey($secret))) {
        throw new InvalidArgumentException('The signing key does not match the approved release key.');
    }
    $message = "darmaltoon:release-manifest:v1\0".$json;
    $signature = sodium_crypto_sign_detached($message, $secret);
    if (! sodium_crypto_sign_verify_detached($signature, $message, $public)) {
        throw new InvalidArgumentException('Signature self-verification failed.');
    }
    $output = fopen($signaturePath, 'xb');
    if ($output === false) {
        throw new InvalidArgumentException('Unable to create the signature file.');
    }
    try {
        if (fwrite($output, $signature) !== SODIUM_CRYPTO_SIGN_BYTES || ! fflush($output)) {
            throw new InvalidArgumentException('Signature write failed; discard the output.');
        }
    } finally {
        fclose($output);
    }
    fwrite(STDOUT, "Detached release signature created. No release was published.\n");
} catch (Throwable $error) {
    fwrite(STDERR, "Release signing failed. Review local inputs and key authorization.\n");
    $status = 1;
} finally {
    if (is_string($secret)) {
        sodium_memzero($secret);
    }
}

exit($status);
