<?php

namespace App\Services\Licensing;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Candidate claim format only. It cannot authorize a reactivation, allocate a
 * revision, sign a token, publish an endpoint, or clear a recorded denial.
 */
final readonly class DesktopRefreshRecoveryContract
{
    public const PURPOSE = 'desktop_refresh_recovery';

    public function __construct(private SignedTokenVerifier $tokens) {}

    /**
     * The future caller must independently confirm active server state and
     * obtain both revisions from a trusted, serialized authority. No input from
     * a client may select the recovery authorization or authority revision.
     */
    public function payload(
        string $deniedLease,
        string $signedDenial,
        string $replacementLease,
        string $deviceId,
        int $recordedDenialRevision,
        int $recoveryRevision,
        DateTimeImmutable $serverNow,
    ): array {
        $prior = $this->tokens->verify($deniedLease, purpose: 'offline_lease', allowExpired: true);
        $denial = $this->tokens->verify($signedDenial, purpose: DesktopRefreshDenialContract::PURPOSE, allowExpired: true);
        $next = $this->tokens->verify($replacementLease, purpose: 'offline_lease');
        $scope = [];
        foreach (['tenant_id', 'subscription_id', 'license_id', 'activation_id', 'device_id'] as $field) {
            $value = $prior[$field] ?? null;
            if (! is_string($value) || preg_match('/\A[!-~]{1,128}\z/', $value) !== 1
                || ($denial[$field] ?? null) !== $value || ($next[$field] ?? null) !== $value) {
                throw new InvalidArgumentException('Recovery does not match the exact denied Windows activation.');
            }
            $scope[$field] = $value;
        }

        $now = $serverNow->getTimestamp();
        $deniedDigest = hash('sha256', $deniedLease);
        $replacementDigest = hash('sha256', $replacementLease);
        $denialIssued = $denial['issued_at'] ?? null;
        $denialExpires = $denial['expires_at'] ?? null;
        $priorIssued = $prior['issued_at'] ?? null;
        $nextIssued = $next['issued_at'] ?? null;
        $nextExpires = $next['expires_at'] ?? null;
        $priorVersion = $prior['license_version'] ?? null;
        $nextVersion = $next['license_version'] ?? null;
        if (($prior['platform'] ?? null) !== 'windows' || ($denial['platform'] ?? null) !== 'windows'
            || ($next['platform'] ?? null) !== 'windows' || ! hash_equals($scope['device_id'], $deviceId)
            || ($denial['lease_sha256'] ?? null) !== $deniedDigest || $replacementDigest === $deniedDigest
            || ! in_array($denial['reason'] ?? null, ['activation_revoked', 'license_revoked', 'subscription_inactive'], true)
            || $recordedDenialRevision <= 0 || ($denial['authority_revision'] ?? null) !== $recordedDenialRevision
            || $recoveryRevision <= $recordedDenialRevision
            || ! is_int($priorVersion) || $priorVersion <= 0 || ($denial['license_version'] ?? null) !== $priorVersion
            || ! is_int($nextVersion) || $nextVersion < $priorVersion
            || ! is_int($priorIssued) || $priorIssued <= 0 || ! is_int($denialIssued) || $denialIssued < $priorIssued
            || ! is_int($denialExpires) || $denialExpires <= $denialIssued || $denialExpires - $denialIssued > 900
            || ! is_int($nextIssued) || $nextIssued <= $denialIssued || $nextIssued > $now
            || ! is_int($nextExpires) || $nextExpires <= $now || $now > 253_402_299_799) {
            throw new InvalidArgumentException('Recovery requires the recorded denial and a newer valid replacement.');
        }

        return [
            'v' => 1,
            'purpose' => self::PURPOSE,
            'platform' => 'windows',
            ...$scope,
            'denied_license_version' => $priorVersion,
            'replacement_license_version' => $nextVersion,
            'denied_lease_sha256' => $deniedDigest,
            'denial_sha256' => hash('sha256', $signedDenial),
            'replacement_lease_sha256' => $replacementDigest,
            'denial_revision' => $recordedDenialRevision,
            'authority_revision' => $recoveryRevision,
            'issued_at' => $now,
            'expires_at' => min($now + 900, $nextExpires),
        ];
    }
}
