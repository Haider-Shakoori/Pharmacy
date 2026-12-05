<?php

namespace App\Services\Licensing;

use App\Services\Subscriptions\EntitlementPolicy;

/**
 * A trusted adapter selects one factory after examining the authoritative
 * state; there is intentionally no constructor or parser accepting JSON.
 */
final readonly class ChannelPolicyEvidence
{
    private function __construct(
        public ?EntitlementPolicy $verifiedActivePolicy,
        public bool $confirmedLegacy,
    ) {}

    public static function verifiedActive(EntitlementPolicy $policy): self
    {
        return new self($policy, false);
    }

    public static function confirmedLegacy(): self
    {
        return new self(null, true);
    }

    /** Pending, invalid, or unavailable evidence for a projected subscription. */
    public static function projectedPolicyUnverified(): self
    {
        return new self(null, false);
    }
}
