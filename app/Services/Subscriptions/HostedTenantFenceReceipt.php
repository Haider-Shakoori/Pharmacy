<?php

namespace App\Services\Subscriptions;

/** Storage acknowledgement only. Not a rollout observation or access grant. */
final readonly class HostedTenantFenceReceipt
{
    public function __construct(
        public string $publicationId,
        public int $reservedEpoch,
        public int $observedCentralEpoch,
        public string $planDigest,
    ) {}
}
