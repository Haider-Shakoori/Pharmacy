<?php

namespace App\Services\Licensing;

use App\Enums\EntitlementChannel;
use App\Enums\NativeOperatingMode;
use App\Enums\SubscriptionEdition;
use App\Models\LicenseSupportAction;
use App\Models\PlatformAdmin;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

final class ConnectedWindowsActivationGrant
{
    public const TABLE = 'connected_windows_activation_grants';

    public const KEY_PREFIX = 'PHC-';

    public static function enabled(): bool
    {
        return config('license_standalone_activation.enabled') === true
            && config('license_standalone_activation.connected_windows_enabled') === true
            && config('license_standalone_activation.connected_windows_grants_enabled') === true;
    }

    /** Called only inside the current release's ordered activation authority locks. */
    public function issue(
        Connection $db,
        PublishedLicenseEntitlement $active,
        CentralDeviceQuotaRuntime $quotas,
        CentralDeviceQuotaSubject $subject,
        string $deviceId,
        DevicePublicKey $publicKey,
        PlatformAdmin $actor,
    ): array {
        $now = now()->getTimestamp();
        if (! self::enabled() || $db->getName() !== 'central' || $db->transactionLevel() !== 1
            || ! Str::isUuid($deviceId)
            || ! in_array($active->policy->edition, [SubscriptionEdition::AllInOne, SubscriptionEdition::Custom], true)
            || ! $active->policy->allowsChannel(EntitlementChannel::Windows)
            || ($active->policy->usesExplicitModes()
                ? ($active->policy->toArray()['desktop_mode'] !== NativeOperatingMode::OnlineOnly->value
                    || config('license_standalone_activation.explicit_online_mode_enabled') !== true)
                : ! $active->policy->allowsChannel(EntitlementChannel::DesktopCloudSync))
            || $active->policy->toArray()['offline_verification_seconds'] === 0
            || $db->table(StandaloneInstallationAllocation::TABLE)
                ->where('subscription_id', $active->subscriptionId)->useWritePdo()->exists()) {
            throw $this->denied();
        }

        $admin = PlatformAdmin::query()->lockForUpdate()->find($actor->getKey());
        if ($admin === null || ! $admin->is_active || config('license_security.write_enabled') !== true
            || config('entitlement_admin.enabled') !== true
            || ! in_array((string) $admin->id, (array) config('license_security.write_admin_ids', []), true)
            || $quotas->evaluateLocked($db, $subject, $deviceId, 'windows', $now) !== DeviceQuotaDecision::Allowed
            || $db->table('license_activations')->where('license_id', $active->licenseId)
                ->where('device_id', $deviceId)->lockForUpdate()->first(['id']) !== null) {
            throw $this->denied();
        }

        $rows = $db->table(self::TABLE)->where('license_id', $active->licenseId)->where('device_id', $deviceId);
        $previous = (clone $rows)->orderByDesc('activation_key_version')->lockForUpdate()->first();
        if ($previous !== null && (int) $previous->activation_key_version >= 2_147_483_647) {
            throw $this->denied();
        }
        $expires = min($now + 1800, $active->subscriptionExpiresAt);
        if ($expires <= $now) {
            throw $this->denied();
        }

        // Reissuing invalidates unfinished proof challenges for the old key.
        // The old row stays intact for audit. Grants never reserve a device
        // slot; redemption checks available capacity in the same lock scope.
        (clone $rows)->whereNull('consumed_at_epoch')->whereNull('invalidated_at_epoch')
            ->update(['invalidated_at_epoch' => $now]);
        $id = (string) Str::ulid();
        $key = self::KEY_PREFIX.strtoupper(bin2hex(random_bytes(24)));
        $version = (int) ($previous?->activation_key_version ?? 0) + 1;
        $db->table(self::TABLE)->insert([
            'id' => $id,
            'license_id' => $active->licenseId,
            'license_version' => $active->licenseVersion,
            'entitlement_version' => $active->publishedVersion,
            'device_id' => $deviceId,
            'device_key_fingerprint' => $publicKey->fingerprint,
            'platform_admin_id' => $admin->id,
            'activation_key_hash' => hash('sha256', $key),
            'activation_key_version' => $version,
            'issued_at_epoch' => $now,
            'expires_at_epoch' => $expires,
        ]);
        LicenseSupportAction::query()->create([
            'license_id' => $active->licenseId,
            'platform_admin_id' => $admin->id,
            'action' => 'connected_windows_key_issued',
            'metadata' => ['grant_id' => $id, 'key_version' => $version, 'entitlement_version' => $active->publishedVersion],
        ]);

        return ['grant_id' => $id, 'activation_key' => $key, 'expires_at' => $expires];
    }

    public static function valid(
        ?object $row, PublishedLicenseEntitlement $active, string $deviceId, DevicePublicKey $key, string $hash, int $now,
    ): bool {
        return $row !== null && self::enabled()
            && $row->license_id === $active->licenseId
            && (int) $row->license_version === $active->licenseVersion
            && (int) $row->entitlement_version === $active->publishedVersion
            && $row->device_id === $deviceId && $row->invalidated_at_epoch === null
            && (int) $row->issued_at_epoch <= $now
            && (($row->consumed_at_epoch === null && $row->activation_id === null && (int) $row->expires_at_epoch > $now)
                || ($row->consumed_at_epoch !== null && $row->activation_id !== null))
            && hash_equals($row->activation_key_hash, $hash)
            && hash_equals($row->device_key_fingerprint, $key->fingerprint);
    }

    private function denied(): AuthenticationException
    {
        return new AuthenticationException('The connected Windows activation grant is unavailable.');
    }
}
