<?php

namespace App\Services\Licensing;

use App\Enums\SubscriptionEdition;
use App\Models\LicenseActivation;
use App\Models\LicenseSupportAction;
use App\Models\PlatformAdmin;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Independent installations cannot each consume the subscription's entire
 * user/branch/LAN allowance. Reservations are durable even after revocation:
 * a revoked offline installation might retain a valid cached lease and data.
 * Recycling or transferring reservations requires a separate recovery workflow.
 */
final class StandaloneInstallationAllocation
{
    public const TABLE = 'standalone_installation_allocations';

    public static function validate(array $policy, array $allocation): array
    {
        if (array_keys($allocation) !== ['id', 'max_active_users', 'max_branches', 'max_lan_terminals']
            || ! is_string($allocation['id']) || ! Str::isUlid($allocation['id'])) {
            throw new \InvalidArgumentException('Invalid standalone allocation.');
        }
        foreach (['max_active_users', 'max_branches', 'max_lan_terminals'] as $field) {
            if (! is_int($allocation[$field]) || $allocation[$field] < ($field === 'max_active_users' ? 1 : 0)
                || $allocation[$field] > $policy[$field]) {
                throw new \InvalidArgumentException('Invalid standalone allocation allowance.');
            }
        }

        return $allocation;
    }

    public function forDevice(Connection $db, PublishedLicenseEntitlement $active, string $deviceId, bool $createSingle = false): array
    {
        $policy = $this->policy($db, $active, $deviceId);
        $rows = $db->table(self::TABLE)->where('subscription_id', $active->subscriptionId)->lockForUpdate()->get();
        $existing = $rows->firstWhere('device_id', $deviceId);
        if ($existing === null && $createSingle && $policy['max_windows_devices'] === 1 && $rows->isEmpty()) {
            $id = (string) Str::ulid();
            $db->table(self::TABLE)->insert([
                'id' => $id, 'subscription_id' => $active->subscriptionId, 'device_id' => $deviceId,
                'max_active_users' => $policy['max_active_users'], 'max_branches' => $policy['max_branches'],
                'max_lan_terminals' => $policy['max_lan_terminals'], 'reserved_at_epoch' => now()->getTimestamp(),
            ]);
            $rows = $db->table(self::TABLE)->where('subscription_id', $active->subscriptionId)->lockForUpdate()->get();
            $existing = $rows->firstWhere('device_id', $deviceId);
        }
        if ($existing === null) {
            throw $this->denied();
        }
        $this->assertBudget($rows, $policy);

        return self::validate($policy, $this->document($existing));
    }

    /** Call only inside HostedReleasedLicenseAuthority::withCurrent. */
    public function reserve(Connection $db, PublishedLicenseEntitlement $active, string $deviceId,
        int $users, int $branches, int $lan, PlatformAdmin $actor): array
    {
        $policy = $this->policy($db, $active, $deviceId);
        $admin = PlatformAdmin::query()->lockForUpdate()->find($actor->getKey());
        if ($admin === null || ! $admin->is_active || config('license_security.write_enabled') !== true
            || config('entitlement_admin.enabled') !== true
            || ! in_array((string) $admin->id, (array) config('license_security.write_admin_ids', []), true)) {
            throw $this->denied();
        }
        $rows = $db->table(self::TABLE)->where('subscription_id', $active->subscriptionId)->lockForUpdate()->get();
        $existing = $rows->firstWhere('device_id', $deviceId);
        $allocation = self::validate($policy, [
            'id' => $existing?->id ?? (string) Str::ulid(),
            'max_active_users' => $users, 'max_branches' => $branches, 'max_lan_terminals' => $lan,
        ]);
        if ($existing !== null) {
            if ($this->document($existing) !== $allocation) {
                throw $this->denied();
            }
            $this->assertBudget($rows, $policy);

            return $allocation;
        }
        $this->assertBudget($rows->concat([(object) $allocation]), $policy);
        $db->table(self::TABLE)->insert([
            ...$allocation, 'subscription_id' => $active->subscriptionId, 'device_id' => $deviceId,
            'platform_admin_id' => $admin->id, 'reserved_at_epoch' => now()->getTimestamp(),
        ]);
        LicenseSupportAction::query()->create([
            'license_id' => $active->licenseId, 'platform_admin_id' => $admin->id,
            'action' => 'standalone_allocation_reserved',
            'metadata' => ['allocation_id' => $allocation['id'], 'users' => $users, 'branches' => $branches, 'lan' => $lan],
        ]);

        return $allocation;
    }

    /** Issue or reissue only an unconsumed, explicitly reserved installation key.
     * The plaintext is returned once; neither ledger nor audit stores it. */
    public function issueKey(Connection $db, PublishedLicenseEntitlement $active, string $deviceId,
        int $users, int $branches, int $lan, PlatformAdmin $actor): array
    {
        $allocation = $this->reserve($db, $active, $deviceId, $users, $branches, $lan, $actor);
        $query = $db->table(self::TABLE)->where('id', $allocation['id']);
        $row = (clone $query)->lockForUpdate()->first();
        if ($row === null || $row->platform_admin_id === null || $row->activation_id !== null
            || $row->consumed_at_epoch !== null || (int) $row->activation_key_version >= 2_147_483_647
            || $db->table('license_activations')->where('license_id', $active->licenseId)
                ->where('device_id', $deviceId)->lockForUpdate()->first() !== null) {
            throw $this->denied();
        }
        $key = 'PHM-'.strtoupper(bin2hex(random_bytes(24)));
        $version = (int) $row->activation_key_version + 1;
        $query->update(['activation_key_hash' => hash('sha256', $key), 'activation_key_version' => $version]);
        LicenseSupportAction::query()->create([
            'license_id' => $active->licenseId, 'platform_admin_id' => $actor->id,
            'action' => 'standalone_allocation_key_issued',
            'metadata' => ['allocation_id' => $allocation['id'], 'key_version' => $version],
        ]);

        return ['allocation' => $allocation, 'activation_key' => $key];
    }

    /**
     * A replacement may take a revoked installation's reserved capacity only
     * after every possible prior v2 offline lease has expired. The old
     * activation, enrollment and support history remain intact. This authorizes
     * a new installation, not an existing-database credential reset.
     */
    public function replace(Connection $db, PublishedLicenseEntitlement $active, string $allocationId,
        string $replacementDeviceId, PlatformAdmin $actor, string $reason): array
    {
        $policy = $this->policy($db, $active, $replacementDeviceId);
        $admin = PlatformAdmin::query()->lockForUpdate()->find($actor->id);
        if ($admin === null || ! $admin->is_active || config('license_security.write_enabled') !== true
            || config('entitlement_admin.enabled') !== true
            || ! in_array((string) $admin->id, (array) config('license_security.write_admin_ids', []), true)
            || ! in_array($reason, ['device_lost', 'hardware_replacement', 'security_incident'], true)) {
            throw $this->denied();
        }
        $rows = $db->table(self::TABLE)->where('subscription_id', $active->subscriptionId)->lockForUpdate()->get();
        $row = $rows->firstWhere('id', $allocationId);
        if ($row === null || $rows->firstWhere('device_id', $replacementDeviceId) !== null) {
            throw $this->denied();
        }
        $this->assertBudget($rows, $policy);
        $old = LicenseActivation::query()->where('license_id', $active->licenseId)
            ->where('device_id', $row->device_id)->where('platform', 'windows')->lockForUpdate()->first();
        if ($old === null || $old->revoked_at === null
            || ($row->activation_id !== null && $row->activation_id !== $old->id)
            || $old->revoked_at->getTimestamp() + 604800 > now()->getTimestamp()
            || $db->table('license_activations')->where('license_id', $active->licenseId)
                ->where('device_id', $replacementDeviceId)->lockForUpdate()->first() !== null) {
            throw $this->denied();
        }
        // The old device is permanently revoked. The old allocation key
        // hash is invalidated; new proof is required for the replacement.
        $db->table(self::TABLE)->where('id', $row->id)->update([
            'device_id' => $replacementDeviceId, 'platform_admin_id' => $admin->id,
            'activation_id' => null, 'activation_key_hash' => null,
            'consumed_at_epoch' => null, 'reserved_at_epoch' => now()->getTimestamp(),
        ]);
        LicenseSupportAction::query()->create([
            'license_id' => $active->licenseId, 'license_activation_id' => $old->id,
            'platform_admin_id' => $admin->id, 'action' => 'standalone_allocation_transferred',
            'metadata' => ['allocation_id' => $row->id, 'reason_code' => $reason,
                'new_device_id' => $replacementDeviceId],
        ]);

        return $this->issueKey($db, $active, $replacementDeviceId, (int) $row->max_active_users,
            (int) $row->max_branches, (int) $row->max_lan_terminals, $admin);
    }

    private function policy(Connection $db, PublishedLicenseEntitlement $active, string $deviceId): array
    {
        if ($db->getName() !== 'central' || $db->transactionLevel() !== 1
            || $active->policy->edition !== SubscriptionEdition::DesktopOnly || ! Str::isUuid($deviceId)) {
            throw $this->denied();
        }

        return $active->policy->toArray();
    }

    private function document(object $row): array
    {
        return ['id' => $row->id, 'max_active_users' => (int) $row->max_active_users,
            'max_branches' => (int) $row->max_branches, 'max_lan_terminals' => (int) $row->max_lan_terminals];
    }

    private function assertBudget($rows, array $policy): void
    {
        if ($rows->count() > $policy['max_windows_devices']) {
            throw $this->denied();
        }
        foreach (['max_active_users', 'max_branches', 'max_lan_terminals'] as $field) {
            if ($rows->sum($field) > $policy[$field]) {
                throw $this->denied();
            }
        }
        foreach ($rows as $row) {
            self::validate($policy, $this->document($row));
        }
    }

    private function denied(): AuthenticationException
    {
        return new AuthenticationException('The standalone installation has no valid reserved capacity.');
    }
}
