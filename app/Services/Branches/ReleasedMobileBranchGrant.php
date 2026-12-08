<?php

namespace App\Services\Branches;

use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\SignedTokenVerifier;
use App\Services\Mobile\ReleasedMobileAccessService;
use Illuminate\Auth\AuthenticationException;

/** Staged issuer, called only inside the released device-proof transaction. */
final readonly class ReleasedMobileBranchGrant
{
    public const PURPOSE = 'released_mobile_branch_offline';

    public function __construct(
        private SignedTokenVerifier $tokens,
        private OfflineLeaseSigner $signer,
    ) {}

    public function issue(array $scope, string $access, string $entitlement, string $session): ?string
    {
        if (config('pharmacy.branch_management.mobile_offline_grants') !== true) {
            return null;
        }
        $a = $this->tokens->verify($access, ReleasedMobileAccessService::ACCESS);
        $e = $this->tokens->verify($entitlement, 'license_entitlements');
        $s = $this->tokens->verify($session, 'released_mobile_offline_session');
        $now = now()->getTimestamp();
        $end = min($now + 900, $a['expires_at'], $e['expires_at'], $s['expires_at'], $e['subscription_expires_at']);
        $identity = [];
        foreach (['tenant_id', 'subscription_id', 'license_id', 'license_version', 'entitlement_version',
            'activation_id', 'device_id', 'platform', 'device_key_fingerprint'] as $field) {
            if (! isset($a[$field]) || $a[$field] !== ($e[$field] ?? null) || $a[$field] !== ($s[$field] ?? null)) {
                throw new AuthenticationException('Branch grant device authority mismatch.');
            }
            $identity[$field] = $a[$field];
        }
        if ($a['user_id'] !== $s['user_id'] || $a['session_version'] !== $s['session_version']
            || $s['entitlement_sha256'] !== hash('sha256', $entitlement)
            || $a['permissions'] !== $s['permissions'] || $a['permissions'] !== $scope['permissions']
            || $scope['tenant_id'] !== $a['tenant_id'] || $scope['user_id'] !== (string) $a['user_id']
            || $scope['schema_version'] !== 1 || ! in_array($scope['mode'], ['all', 'assigned'], true)
            || ! preg_match('/\A[a-f0-9]{64}\z/', $scope['revision'])
            || $s['issued_at'] !== $e['issued_at'] || $s['expires_at'] !== $e['expires_at']
            || $now < max($a['issued_at'], $e['issued_at'], $s['issued_at'])
            || ($e['policy']['mobile'] ?? false) !== true
            || ($e['policy']['offline_verification_seconds'] ?? 0) <= 0
            || $end <= $now) {
            throw new AuthenticationException('Branch grant session authority mismatch.');
        }
        if ($scope['branch_ids'] === [] || $scope['location_ids'] === []) {
            return null;
        }
        $token = $this->signer->sign([
            'v' => 1, 'schema_version' => 1, 'purpose' => self::PURPOSE,
            ...$identity,
            'user_id' => (string) $a['user_id'], 'session_version' => $a['session_version'],
            'mode' => $scope['mode'], 'revision' => $scope['revision'],
            'branch_ids' => $scope['branch_ids'], 'location_ids' => $scope['location_ids'],
            'permissions' => $scope['permissions'],
            'locations' => array_map(fn (array $row): array => [
                'id' => $row['id'], 'branch_id' => $row['branch_id'],
            ], $scope['locations']),
            'session_sha256' => hash('sha256', $access),
            'activation_lease_sha256' => hash('sha256', $entitlement),
            'offline_session_sha256' => hash('sha256', $session),
            'issued_at' => $now, 'expires_at' => $end,
        ]);

        return strlen($token) <= (int) config('pharmacy.security.max_signed_token_bytes', 8192) ? $token : null;
    }
}
