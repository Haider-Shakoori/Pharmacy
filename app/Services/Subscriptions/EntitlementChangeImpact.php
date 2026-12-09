<?php

namespace App\Services\Subscriptions;

/**
 * A review result, not approval to change entitlements or move data.
 */
final readonly class EntitlementChangeImpact
{
    /**
     * @param  array<string, array{current: int, proposed: int, observed: ?int}>  $resources
     * @param  list<string>  $overLimitResources
     * @param  list<string>  $unknownUsage
     * @param  list<string>  $reducedResourceLimits
     * @param  list<string>  $accessLosses
     * @param  list<string>  $featureLosses
     * @param  list<string>  $blockers
     */
    public function __construct(
        public int $currentRevision,
        public int $proposedRevision,
        public array $resources,
        public array $overLimitResources,
        public array $unknownUsage,
        public array $reducedResourceLimits,
        public array $accessLosses,
        public array $featureLosses,
        public bool $offlineVerificationReduced,
        public bool $requiresDataMigrationReview,
        public array $blockers,
    ) {}

    public function readyForReview(): bool
    {
        return $this->blockers === [];
    }
}
