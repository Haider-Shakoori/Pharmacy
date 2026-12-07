<?php

namespace App\Services\Licensing;

use Illuminate\Auth\AuthenticationException;
use InvalidArgumentException;

/**
 * Validates a device token against the exact already-authorized publication.
 * Never use queued/observational policy or caller-provided identity to build
 * the trusted inputs. This service must not be a legacy fallback.
 */
final readonly class ActiveLicenseEntitlementVerifier
{
    public function __construct(private SignedTokenVerifier $tokens) {}

    public function verify(
        string $token,
        PublishedLicenseEntitlement $active,
        string $activationId,
        string $deviceId,
        string $platform,
        int $trustedNow,
        ?string $deviceKeyFingerprint = null,
        ?array $offlineAllocation = null,
    ): LicenseEntitlementClaims {
        if (strlen($token) > 8192 || $trustedNow < 1) {
            throw $this->reject();
        }

        $payload = $this->tokens->verify($token, purpose: LicenseEntitlementClaims::PURPOSE, allowExpired: true);
        $issuedAt = $payload['issued_at'] ?? null;
        $expiresAt = $payload['expires_at'] ?? null;
        if (! is_int($issuedAt) || ! is_int($expiresAt) || $issuedAt > $trustedNow || $expiresAt <= $trustedNow) {
            throw $this->reject();
        }

        try {
            $expected = LicenseEntitlementClaims::forDevice($active, $activationId, $deviceId, $platform, $issuedAt, $deviceKeyFingerprint, $offlineAllocation);
        } catch (InvalidArgumentException) {
            throw $this->reject();
        }

        $canonical = json_encode($expected->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $body = rtrim(strtr(base64_encode($canonical), '+/', '-_'), '=');
        [, $providedBody] = explode('.', $token);
        // Match the signed canonical bytes, not merely the parsed fields.
        // This rejects duplicate keys, extra grants and altered encodings.
        if (! hash_equals($body, $providedBody)) {
            throw $this->reject();
        }

        // This records a canonical server verification, not proof that a
        // disconnected client currently possesses or accepts the lease.
        app(LicenseLeaseObservations::class)->verified($expected, $trustedNow);

        return $expected;
    }

    private function reject(): AuthenticationException
    {
        return new AuthenticationException('The device entitlement does not match the active publication.');
    }
}
