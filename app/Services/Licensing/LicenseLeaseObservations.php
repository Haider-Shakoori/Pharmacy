<?php

namespace App\Services\Licensing;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Optional central audit evidence, not an entitlement authority. Records only
 * canonical claim observations within the caller's existing central transaction.
 * Never stores a signed envelope, key, user identity or operational data.
 */
final class LicenseLeaseObservations
{
    public const TABLE = 'license_lease_observations';

    public function issued(LicenseEntitlementClaims $claims): void
    {
        if (! $this->enabled($claims)) {
            return;
        }

        $payload = $claims->toArray();
        $db = $this->transaction();
        $db->table(self::TABLE)->upsert([[
            'id' => $this->identity($payload),
            'tenant_id' => $payload['tenant_id'],
            'subscription_id' => $payload['subscription_id'],
            'activation_id' => $payload['activation_id'],
            'platform' => $payload['platform'],
            'license_version' => $payload['license_version'],
            'entitlement_version' => $payload['entitlement_version'],
            'issued_at_epoch' => $payload['issued_at'],
            'expires_at_epoch' => $payload['expires_at'],
        ]], ['id'], ['id']);
    }

    public function verified(LicenseEntitlementClaims $claims, int $now): void
    {
        if (! $this->enabled($claims)) {
            return;
        }

        $db = $this->transaction();
        // Do not fabricate issuance history for older, unobserved leases.
        // A repeated verification may advance but never regress the timestamp.
        $db->table(self::TABLE)->where('id', $this->identity($claims->toArray()))
            ->where(fn ($query) => $query->whereNull('last_verified_at_epoch')
                ->orWhere('last_verified_at_epoch', '<', $now))
            ->update(['last_verified_at_epoch' => $now]);
    }

    private function enabled(LicenseEntitlementClaims $claims): bool
    {
        return config('license_security.lease_observations_enabled') === true
            && isset($claims->toArray()['device_key_fingerprint']);
    }

    private function transaction(): Connection
    {
        $db = DB::connection('central');
        if ($db->transactionLevel() < 1) {
            throw new LogicException('Lease observations require the central licensing transaction.');
        }

        return $db;
    }

    private function identity(array $payload): string
    {
        return hash('sha256', "darmaltoon.lease-observation.v1\0".json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
