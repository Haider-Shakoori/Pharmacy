<?php

namespace App\Services\Licensing;

use Illuminate\Database\Connection;

interface CentralDeviceQuotaReader
{
    /**
     * Use the caller's exact central connection/transaction. The caller must
     * have locked the subject and the authoritative pointer, in the same lock
     * order used by publication and inventory writers. Never read queued,
     * acknowledged, staged or observation-only state as active proof.
     */
    public function readLocked(Connection $connection, CentralDeviceQuotaSubject $subject): CentralDeviceQuotaEvidence;

    /**
     * Authoritative current device state and target occupancy under the same
     * locks. No eventual estimates, cross-connection counts or user input.
     *
     * @return array{existing_platform: ?string, existing_active: bool, active_requested_platform_count: int}
     */
    public function inventoryLocked(
        Connection $connection,
        CentralDeviceQuotaSubject $subject,
        string $deviceId,
        string $requestedPlatform,
    ): array;
}
