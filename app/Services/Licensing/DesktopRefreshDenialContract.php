<?php

namespace App\Services\Licensing;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Unregistered claim format only. This service never decides a revocation,
 * signs evidence, changes the refresh response, or persists a denial.
 */
final readonly class DesktopRefreshDenialContract
{
    public const PURPOSE = 'desktop_refresh_denial';

    private const REASONS = ['activation_revoked', 'license_revoked', 'subscription_inactive'];

    public function __construct(private SignedTokenVerifier $tokens) {}

    /**
     * A future caller must authenticate the activation and obtain the reason
     * and monotonic revision from locked, authoritative server state. Never
     * pass an HTTP status, user-supplied reason, or sequence guess here.
     */
    public function payload(
        string $originalLease,
        string $deviceId,
        string $reason,
        int $authorityRevision,
        DateTimeImmutable $serverNow,
    ): array {
        if (! in_array($reason, self::REASONS, true) || $authorityRevision <= 0) {
            throw new InvalidArgumentException('A scoped denial reason and positive authority revision are required.');
        }

        $lease = $this->tokens->verify($originalLease, purpose: 'offline_lease', allowExpired: true);
        $now = $serverNow->getTimestamp();
        $licenseVersion = $lease['license_version'] ?? null;
        $leaseIssuedAt = $lease['issued_at'] ?? null;
        if (($lease['platform'] ?? null) !== 'windows'
            || ! is_int($licenseVersion) || $licenseVersion <= 0
            || ! is_int($leaseIssuedAt) || $leaseIssuedAt <= 0 || $leaseIssuedAt > $now
            || $now <= 0 || $now > 253_402_299_799) {
            throw new InvalidArgumentException('An exact previously issued Windows lease is required.');
        }

        $scope = [];
        foreach (['tenant_id', 'subscription_id', 'license_id', 'activation_id', 'device_id'] as $field) {
            $value = $lease[$field] ?? null;
            if (! is_string($value) || preg_match('/\A[!-~]{1,128}\z/', $value) !== 1) {
                throw new InvalidArgumentException('The Windows lease scope is incomplete.');
            }
            $scope[$field] = $value;
        }
        if (! hash_equals($scope['device_id'], $deviceId)) {
            throw new InvalidArgumentException('The Windows installation does not match the lease.');
        }

        return [
            'v' => 1,
            'purpose' => self::PURPOSE,
            'platform' => 'windows',
            ...$scope,
            'license_version' => $licenseVersion,
            'lease_sha256' => hash('sha256', $originalLease),
            'reason' => $reason,
            'authority_revision' => $authorityRevision,
            'issued_at' => $now,
            'expires_at' => $now + 900,
        ];
    }
}
