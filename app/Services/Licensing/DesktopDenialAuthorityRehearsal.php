<?php

namespace App\Services\Licensing;

use App\Enums\LicenseStatus;
use DateTimeImmutable;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Expression;
use LogicException;

/**
 * Unregistered authority rehearsal. Records explicit, exact-scope revocation
 * evidence only. It does not sign or emit a refresh reply or change a license.
 */
final readonly class DesktopDenialAuthorityRehearsal
{
    public const TABLE = 'desktop_denial_authority_events';

    public function __construct(
        private DatabaseManager $database,
        private SignedTokenVerifier $tokens,
        private DesktopRefreshDenialContract $contract,
    ) {}

    public function record(string $originalLease, string $deviceId, DateTimeImmutable $serverNow, bool $stableEnvelope = false): ?array
    {
        $lease = $this->tokens->verify($originalLease, purpose: 'offline_lease', allowExpired: true);
        $scope = [];
        foreach (['tenant_id', 'subscription_id', 'license_id', 'activation_id'] as $field) {
            $value = $lease[$field] ?? null;
            if (! is_string($value) || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $value) !== 1) {
                throw new AuthenticationException('The Windows lease has no exact authority scope.');
            }
            $scope[$field] = $value;
        }

        $version = $lease['license_version'] ?? null;
        if (($lease['platform'] ?? null) !== 'windows' || ($lease['device_id'] ?? null) !== $deviceId
            || $deviceId === '' || ! is_int($version) || $version <= 0) {
            throw new AuthenticationException('The Windows lease does not match the installation.');
        }

        $db = $this->database->connection('central');
        if ($db->getName() !== 'central' || $db->transactionLevel() !== 0) {
            throw new LogicException('Denial rehearsal requires a fresh central transaction.');
        }

        return $db->transaction(function () use ($db, $scope, $version, $originalLease, $deviceId, $serverNow, $stableEnvelope): ?array {
            [$license, $activation] = $this->lockScope($db, $scope, $version, $deviceId);
            $reason = match (true) {
                $license->status === LicenseStatus::Revoked->value || $license->revoked_at !== null => 'license_revoked',
                $license->status !== LicenseStatus::Active->value => throw new LogicException('Unknown license status.'),
                $activation->revoked_at !== null => 'activation_revoked',
                default => null,
            };
            if ($reason === null) {
                return null;
            }

            $events = $db->table(self::TABLE)->where('activation_id', $scope['activation_id']);
            $digest = hash('sha256', $originalLease);
            $retry = (clone $events)->where('lease_sha256', $digest)->where('reason', $reason)->lockForUpdate()->first();
            if ($retry !== null) {
                foreach ($scope as $key => $value) {
                    if (($retry->{$key} ?? null) !== $value) {
                        throw new LogicException('Denial evidence conflicts with the locked activation.');
                    }
                }
                if ($retry->device_id !== $deviceId || (string) $retry->license_version !== (string) $version) {
                    throw new LogicException('Denial evidence does not match the locked lease.');
                }

                $issuedAt = $stableEnvelope ? $serverNow->setTimestamp($this->revision($retry->recorded_at_epoch)) : $serverNow;
                if ($issuedAt > $serverNow) {
                    throw new LogicException('Denial authority observation is ahead of the server clock.');
                }

                return $this->contract->payload($originalLease, $deviceId, $reason, $this->revision($retry->authority_revision), $issuedAt);
            }

            $last = (clone $events)->orderByDesc('authority_revision')->lockForUpdate()->first(['authority_revision']);
            $lastRecovery = $db->table(DesktopRecoveryAuthorityRehearsal::TABLE)->where('activation_id', $scope['activation_id'])
                ->orderByDesc('authority_revision')->lockForUpdate()->first(['authority_revision']);
            $lastRevision = max(
                $last === null ? 0 : $this->revision($last->authority_revision),
                $lastRecovery === null ? 0 : $this->revision($lastRecovery->authority_revision),
            );
            if ($lastRevision >= PHP_INT_MAX - 1) {
                throw new LogicException('The denial authority sequence is exhausted.');
            }
            $revision = $lastRevision + 1;
            $claims = $this->contract->payload($originalLease, $deviceId, $reason, $revision, $serverNow);
            $db->table(self::TABLE)->insert([
                ...$scope,
                'device_id' => $deviceId,
                'license_version' => $version,
                'lease_sha256' => $digest,
                'reason' => $reason,
                'authority_revision' => $revision,
                'recorded_at_epoch' => $claims['issued_at'],
            ]);

            return $claims;
        });
    }

    private function lockScope(Connection $db, array $scope, int $version, string $deviceId): array
    {
        $businesses = $db->table('businesses')->where('tenant_id', $scope['tenant_id']);
        (clone $businesses)->update(['id' => new Expression('id')]);
        $business = $businesses->lockForUpdate()->first(['id', 'tenant_id']);
        $subscription = $business === null ? null : $db->table('subscriptions')->where('id', $scope['subscription_id'])
            ->where('business_id', $business->id)->lockForUpdate()->first(['id']);
        $license = $subscription === null ? null : $db->table('licenses')->where('id', $scope['license_id'])
            ->where('subscription_id', $subscription->id)->lockForUpdate()->first(['id', 'version', 'status', 'revoked_at']);
        $activation = $license === null ? null : $db->table('license_activations')->where('id', $scope['activation_id'])
            ->where('license_id', $license->id)->lockForUpdate()->first(['id', 'platform', 'device_id', 'revoked_at']);

        if ($business === null || $business->tenant_id !== $scope['tenant_id']
            || $subscription === null || $subscription->id !== $scope['subscription_id']
            || $license === null || $license->id !== $scope['license_id'] || (string) $license->version !== (string) $version
            || $activation === null || $activation->id !== $scope['activation_id'] || $activation->platform !== 'windows'
            || $activation->device_id !== $deviceId) {
            throw new AuthenticationException('The signed lease does not match an authoritative Windows activation.');
        }

        return [$license, $activation];
    }

    private function revision(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value)) || (int) $value <= 0 || (string) (int) $value !== (string) $value) {
            throw new LogicException('Stored denial authority revision is invalid.');
        }

        return (int) $value;
    }
}
