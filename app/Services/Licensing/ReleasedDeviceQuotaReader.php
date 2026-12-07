<?php

namespace App\Services\Licensing;

use Illuminate\Database\Connection;

/**
 * Central inventory reader scoped to one already authorized release callback.
 * The caller must retain the business/subscription and license row locks.
 */
final readonly class ReleasedDeviceQuotaReader implements CentralDeviceQuotaReader
{
    public function __construct(
        private Connection $central,
        private PublishedLicenseEntitlement $entitlement,
    ) {}

    public function readLocked(Connection $connection, CentralDeviceQuotaSubject $subject): CentralDeviceQuotaEvidence
    {
        $this->assertScope($connection, $subject);

        return CentralDeviceQuotaEvidence::active($this->entitlement);
    }

    public function inventoryLocked(
        Connection $connection,
        CentralDeviceQuotaSubject $subject,
        string $deviceId,
        string $requestedPlatform,
    ): array {
        $this->assertScope($connection, $subject);

        $inventory = $connection->table('license_activations')->where('license_id', $subject->licenseId);
        $device = (clone $inventory)->where('device_id', $deviceId)->lockForUpdate()->first(['platform', 'revoked_at']);
        // Locking read avoids an older MySQL repeatable-read snapshot.
        $count = (clone $inventory)->where('platform', $requestedPlatform)
            ->whereNull('revoked_at')->lockForUpdate()->get(['id'])->count();

        return [
            'existing_platform' => $device?->platform,
            'existing_active' => $device !== null && $device->revoked_at === null,
            'active_requested_platform_count' => $count,
        ];
    }

    private function assertScope(Connection $connection, CentralDeviceQuotaSubject $subject): void
    {
        if ($connection !== $this->central || $connection->getName() !== 'central' || $connection->transactionLevel() !== 1
            || $subject->tenantId !== $this->entitlement->tenantId || $subject->subscriptionId !== $this->entitlement->subscriptionId
            || $subject->licenseId !== $this->entitlement->licenseId || $subject->licenseVersion !== $this->entitlement->licenseVersion
            || $subject->expectedActiveRevision !== $this->entitlement->publishedVersion) {
            throw new CentralDeviceQuotaUnavailable('The released device quota scope does not match.');
        }
    }
}
