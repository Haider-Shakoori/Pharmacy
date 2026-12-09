<?php

namespace App\Services\Subscriptions;

use Closure;
use Illuminate\Database\Connection;
use LogicException;

/** In-process evidence valid only inside the exact released transaction pair. */
final class ReleasedPolicyExecutionScope
{
    private ?array $active = null;

    public function run(Connection $central, Connection $tenant, HostedEntitlementPublication $publication, Closure $operation): mixed
    {
        if ($this->active !== null || $central->transactionLevel() !== 1 || $tenant->transactionLevel() !== 1) {
            throw new LogicException('Invalid released execution scope.');
        }
        $this->active = [$central, $tenant, $publication];
        try {
            return $operation();
        } finally {
            $this->active = null;
        }
    }

    public function matches(Connection $central, Connection $tenant, string $tenantId, string $subscriptionId, string $quota): bool
    {
        if ($this->active === null || $central->transactionLevel() !== 1 || $tenant->transactionLevel() !== 1) {
            return false;
        }
        [$c, $t, $publication] = $this->active;

        return $central === $c && $tenant === $t && $publication->tenantId === $tenantId
            && $publication->subscriptionId === $subscriptionId
            && hash_equals($publication->tenantQuotaCandidate(), $quota);
    }

    public function currentPublication(Connection $central, Connection $tenant, string $tenantId, ?string $subscriptionId = null): ?HostedEntitlementPublication
    {
        if (! $this->hasTenant($tenant, $tenantId) || $this->active[0] !== $central) {
            return null;
        }
        $publication = $this->active[2];

        return $subscriptionId === null || $publication->subscriptionId === $subscriptionId ? $publication : null;
    }

    public function hasTenant(Connection $tenant, string $tenantId): bool
    {
        return $this->active !== null && $this->active[1] === $tenant
            && $this->active[0]->transactionLevel() === 1 && $tenant->transactionLevel() === 1
            && $this->active[2]->tenantId === $tenantId;
    }
}
