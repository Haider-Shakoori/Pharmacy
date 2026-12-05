<?php

namespace App\Services\Licensing;

use App\Enums\LicenseStatus;
use App\Enums\SubscriptionStatus;
use DateTimeImmutable;

/**
 * Constructed only by a trusted adapter. Not a signature, device, clock or
 * entitlement verifier, and never built directly from request/client input.
 */
final readonly class RuntimeLicenseEvidence
{
    private function __construct(
        public ?RuntimeLicenseState $unverifiedState,
        public ?LicenseStatus $licenseStatus = null,
        public ?SubscriptionStatus $subscriptionStatus = null,
        public ?DateTimeImmutable $subscriptionExpiresAt = null,
        public ?DateTimeImmutable $leaseExpiresAt = null,
    ) {}

    public static function verified(
        LicenseStatus $licenseStatus,
        SubscriptionStatus $subscriptionStatus,
        ?DateTimeImmutable $subscriptionExpiresAt,
        ?DateTimeImmutable $leaseExpiresAt,
    ): self {
        return new self(null, $licenseStatus, $subscriptionStatus, $subscriptionExpiresAt, $leaseExpiresAt);
    }

    public static function verificationRequired(): self
    {
        return new self(RuntimeLicenseState::VerificationRequired);
    }

    public static function tamperDetected(): self
    {
        return new self(RuntimeLicenseState::TamperDetected);
    }

    public static function confirmedLegacy(): self
    {
        // An adapter must establish legacy from the authoritative source.
        // Missing or inconsistent new-format proof must never select legacy.
        return new self(RuntimeLicenseState::Legacy);
    }
}
