<?php

namespace App\Services\Subscriptions;

/**
 * An instruction candidate and CAS receipt, not an applied side effect.
 */
final readonly class HostedRolloutDecision
{
    public function __construct(
        public HostedRolloutStep $step,
        public string $planDigest,
        public string $reason,
        public ?HostedRolloutStoreObservation $expectedCentral = null,
        public ?HostedRolloutStoreObservation $expectedTenant = null,
    ) {}
}
