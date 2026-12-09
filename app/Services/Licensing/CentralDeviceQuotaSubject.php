<?php

namespace App\Services\Licensing;

use InvalidArgumentException;

/** Authoritative subject and active-revision pointer, read under central locks. */
final readonly class CentralDeviceQuotaSubject
{
    public function __construct(
        public string $tenantId,
        public string $subscriptionId,
        public string $licenseId,
        public int $licenseVersion,
        public ?int $expectedActiveRevision,
    ) {
        foreach ([$tenantId, $subscriptionId, $licenseId] as $id) {
            PublishedLicenseEntitlement::requireIdentity($id);
        }

        if ($licenseVersion < 1 || ($expectedActiveRevision !== null && $expectedActiveRevision < 1)) {
            throw new InvalidArgumentException('Invalid device quota subject version.');
        }
    }
}
