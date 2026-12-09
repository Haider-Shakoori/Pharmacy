<?php

namespace App\Services\Subscriptions;

use InvalidArgumentException;
use JsonException;

final readonly class TenantActiveQuotaPolicy
{
    private const KEYS = ['schema_version', 'entitlement_version', 'max_active_users', 'max_branches'];

    private function __construct(
        public int $entitlementVersion,
        public int $maxActiveUsers,
        public int $maxBranches,
    ) {}

    /**
     * Only the tenant-local active projection is an enforcement input.
     * SQL NULL is the legacy state; malformed projections are not legacy.
     */
    public static function fromStorage(?string $json): ?self
    {
        if ($json === null) {
            return null;
        }

        try {
            $policy = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Invalid active tenant quota JSON.', previous: $exception);
        }

        if (! is_array($policy) || count($policy) !== count(self::KEYS) || array_diff(self::KEYS, array_keys($policy)) !== []
            || $policy['schema_version'] !== 1) {
            throw new InvalidArgumentException('Unsupported active tenant quota schema.');
        }

        foreach (array_slice(self::KEYS, 1) as $key) {
            if (! is_int($policy[$key]) || $policy[$key] < ($key === 'max_branches' ? 0 : 1) || $policy[$key] > 2_147_483_647) {
                throw new InvalidArgumentException('Invalid active tenant quota value.');
            }
        }

        return new self($policy['entitlement_version'], $policy['max_active_users'], $policy['max_branches']);
    }

    public function limit(TenantQuotaResource $resource): int
    {
        return match ($resource) {
            TenantQuotaResource::User => $this->maxActiveUsers,
            TenantQuotaResource::Branch => $this->maxBranches,
        };
    }
}
