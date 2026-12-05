<?php

namespace App\Services\Licensing;

/** Reader output, not a persistence mapping and never accepted from a request. */
final readonly class CentralDeviceQuotaEvidence
{
    private function __construct(
        public ?PublishedLicenseEntitlement $active,
        public bool $confirmedLegacy,
    ) {}

    public static function active(PublishedLicenseEntitlement $entitlement): self
    {
        return new self($entitlement, false);
    }

    public static function confirmedLegacy(): self
    {
        return new self(null, true);
    }

    public static function unavailable(): self
    {
        // Includes an unavailable or incomplete read, not just a missing row.
        return new self(null, false);
    }
}
