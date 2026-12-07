<?php

namespace App\Services\Licensing;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use LogicException;

/**
 * Called only inside the released-policy/device proof transaction.
 * The stable grant identity survives a lost response and entitlement refresh.
 * Confirmation is an authenticated client assertion, not remote DB attestation.
 */
final readonly class StandaloneV2Enrollment
{
    public const TABLE = 'standalone_v2_enrollments';

    public const GRANT_PURPOSE = 'standalone_admin_bootstrap_v2';

    public const CONFIRMATION_PURPOSE = 'standalone_setup_confirmation_v2';

    public function __construct(private OfflineLeaseSigner $signer) {}

    public function state(Connection $central, LicenseEntitlementClaims $claims, string $token, int $now): array
    {
        $payload = $claims->toArray();
        $scope = $this->scope($central, $payload, $now);
        $records = $central->table(self::TABLE)->where('activation_id', $payload['activation_id']);
        $record = (clone $records)->lockForUpdate()->first();
        if ($record === null) {
            $central->table(self::TABLE)->insert([
                'activation_id' => $payload['activation_id'],
                'grant_id' => (string) Str::ulid(),
                'scope_sha256' => $scope,
                'created_at_epoch' => $now,
            ]);
            $record = (clone $records)->lockForUpdate()->first();
        }
        $this->requireScope($record, $scope);

        return $this->response($record, $payload, $token, $now);
    }

    /** Advance an existing enrollment only after exact old-token device proof. */
    public function rollForward(Connection $central, array $prior, LicenseEntitlementClaims $current, int $now): void
    {
        $next = $current->toArray();
        foreach (['tenant_id', 'subscription_id', 'license_id', 'license_version', 'activation_id',
            'device_id', 'device_key_fingerprint', 'offline_allocation'] as $identity) {
            if (($prior[$identity] ?? null) !== ($next[$identity] ?? null)) {
                throw $this->reject();
            }
        }
        if (! is_int($prior['issued_at'] ?? null) || ! is_int($prior['entitlement_version'] ?? null)
            || $prior['entitlement_version'] >= $next['entitlement_version']) {
            throw $this->reject();
        }
        // The old token is used only to reconstruct its previous identity,
        // never to grant an expired operational lease.
        $previousScope = $this->scope($central, $prior, $prior['issued_at']);
        $newScope = $this->scope($central, $next, $now);
        $records = $central->table(self::TABLE)->where('activation_id', $next['activation_id']);
        $record = (clone $records)->lockForUpdate()->first();
        if ($record !== null && hash_equals($record->scope_sha256, $newScope)) {
            $this->requireScope($record, $newScope);

            return;
        }
        $this->requireScope($record, $previousScope);
        if ($records->where('scope_sha256', $previousScope)->update(['scope_sha256' => $newScope]) !== 1) {
            throw $this->reject();
        }
    }

    public function confirm(Connection $central, LicenseEntitlementClaims $claims, string $token, string $grantId, string $databaseId, DevicePublicKey $key, string $signature, int $now): array
    {
        $payload = $claims->toArray();
        $scope = $this->scope($central, $payload, $now);
        $records = $central->table(self::TABLE)->where('activation_id', $payload['activation_id']);
        $record = (clone $records)->lockForUpdate()->first();
        $this->requireScope($record, $scope);
        if ($record->grant_id !== $grantId || ! hash_equals($payload['device_key_fingerprint'], $key->fingerprint)
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $databaseId) !== 1
            || ! $key->verifies(self::confirmationPayload($token, $grantId, $databaseId), $signature)) {
            throw $this->reject();
        }

        if ($record->database_id === null) {
            if ((clone $records)->whereNull('database_id')->whereNull('confirmed_at_epoch')->update([
                'database_id' => $databaseId,
                'confirmed_at_epoch' => $now,
            ]) !== 1) {
                throw $this->reject();
            }
            $record = (clone $records)->lockForUpdate()->first();
        } elseif ($record->database_id !== $databaseId) {
            throw $this->reject();
        }

        return $this->response($record, $payload, $token, $now);
    }

    public static function confirmationPayload(string $token, string $grantId, string $databaseId): string
    {
        return "darmaltoon.standalone.setup.confirm.v1\n".$grantId."\n".$databaseId."\n".hash('sha256', $token);
    }

    private function scope(Connection $central, array $payload, int $now): string
    {
        if ($central->getName() !== 'central' || $central->transactionLevel() !== 1) {
            throw new LogicException('Standalone enrollment requires the current central transaction.');
        }
        if (($payload['policy']['edition'] ?? null) !== 'desktop_only'
            || ($payload['policy']['desktop_cloud_sync'] ?? null) !== false
            || ($payload['platform'] ?? null) !== 'windows'
            || ! is_string($payload['device_key_fingerprint'] ?? null)
            || $payload['issued_at'] > $now || $payload['expires_at'] <= $now) {
            throw $this->reject();
        }

        return hash('sha256', json_encode([
            $payload['tenant_id'], $payload['subscription_id'], $payload['license_id'],
            $payload['license_version'], $payload['entitlement_version'], $payload['activation_id'],
            $payload['device_id'], $payload['device_key_fingerprint'], $payload['offline_allocation']['id'] ?? null,
        ], JSON_THROW_ON_ERROR));
    }

    private function requireScope(?object $record, string $scope): void
    {
        if ($record === null || ! hash_equals($record->scope_sha256, $scope)
            || ($record->database_id === null) !== ($record->confirmed_at_epoch === null)) {
            throw $this->reject();
        }
    }

    private function response(object $record, array $payload, string $token, int $now): array
    {
        $confirmed = $record->database_id !== null;
        $signed = $this->signer->sign([
            'v' => 1,
            'purpose' => $confirmed ? self::CONFIRMATION_PURPOSE : self::GRANT_PURPOSE,
            'grant_id' => $record->grant_id,
            'tenant_id' => $payload['tenant_id'],
            'subscription_id' => $payload['subscription_id'],
            'license_id' => $payload['license_id'],
            'license_version' => $payload['license_version'],
            'entitlement_version' => $payload['entitlement_version'],
            'activation_id' => $payload['activation_id'],
            'device_id' => $payload['device_id'],
            'device_key_fingerprint' => $payload['device_key_fingerprint'],
            'entitlement_sha256' => hash('sha256', $token),
            ...($confirmed ? ['database_id' => $record->database_id, 'confirmed_at' => (int) $record->confirmed_at_epoch] : []),
            'issued_at' => $now,
            'expires_at' => $confirmed ? $payload['expires_at'] : min($now + 600, $payload['expires_at']),
        ]);

        return [
            'setup_grant_id' => $record->grant_id,
            'setup_grant' => $confirmed ? null : $signed,
            'setup_confirmation' => $confirmed ? $signed : null,
        ];
    }

    private function reject(): AuthenticationException
    {
        return new AuthenticationException('Standalone administrator enrollment is not authorized.');
    }
}
