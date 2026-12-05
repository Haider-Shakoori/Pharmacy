<?php

namespace App\Services\Licensing;

use App\Enums\SubscriptionStatus;
use Illuminate\Database\Connection;
use InvalidArgumentException;

final readonly class CentralDeviceQuotaRuntime
{
    public function __construct(
        private CentralDeviceQuotaReader $reader,
        private bool $enabled = false,
    ) {}

    /**
     * Not an activation service. Caller owns validated keys/credentials and
     * the business -> subscription -> license -> policy/activation lock order.
     * Treat any exception as denial for this evaluation, never as legacy.
     */
    public function evaluateLocked(
        Connection $connection,
        CentralDeviceQuotaSubject $subject,
        string $deviceId,
        string $requestedPlatform,
        int $trustedNow,
    ): DeviceQuotaDecision {
        if (! $this->enabled) {
            return DeviceQuotaDecision::Legacy;
        }

        if ($connection->getName() !== 'central' || $connection->transactionLevel() < 1) {
            throw new CentralDeviceQuotaUnavailable('Device quota requires the existing central activation transaction.');
        }

        if (! in_array($requestedPlatform, ['windows', 'android', 'ios'], true) || $deviceId === '' || $trustedNow < 1) {
            throw new InvalidArgumentException('Invalid trusted device quota context.');
        }

        $evidence = $this->reader->readLocked($connection, $subject);
        if ($evidence->confirmedLegacy && $subject->expectedActiveRevision === null) {
            return DeviceQuotaDecision::Legacy;
        }

        $entitlement = $evidence->active;
        if ($entitlement === null || $subject->expectedActiveRevision === null
            || $entitlement->tenantId !== $subject->tenantId || $entitlement->subscriptionId !== $subject->subscriptionId
            || $entitlement->licenseId !== $subject->licenseId || $entitlement->licenseVersion !== $subject->licenseVersion
            || $entitlement->publishedVersion !== $subject->expectedActiveRevision
            || ! in_array($entitlement->status, [SubscriptionStatus::Active, SubscriptionStatus::Trial], true)
            || $trustedNow < $entitlement->publishedAt || $trustedNow >= $entitlement->subscriptionExpiresAt) {
            throw new CentralDeviceQuotaUnavailable('No matching current active device quota policy.');
        }

        $policy = $entitlement->policy->toArray();
        $quota = ActiveDeviceQuota::fromActiveProjection(json_encode([
            'schema_version' => 1,
            'state' => 'active',
            'entitlement_version' => $entitlement->publishedVersion,
            'max_windows_devices' => $policy['max_windows_devices'],
            'max_android_devices' => $policy['max_android_devices'],
            'max_ios_devices' => $policy['max_ios_devices'],
        ], JSON_THROW_ON_ERROR));

        $inventory = $this->reader->inventoryLocked($connection, $subject, $deviceId, $requestedPlatform);

        return ActiveDeviceQuota::decide(
            $quota,
            $requestedPlatform,
            $inventory['existing_platform'],
            $inventory['existing_active'],
            $inventory['active_requested_platform_count'],
        );
    }
}
