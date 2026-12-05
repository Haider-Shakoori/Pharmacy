<?php

namespace App\Services\Subscriptions;

use Closure;
use Illuminate\Database\Connection;
use LogicException;

final class TenantQuotaGuard
{
    public const CONNECTION = 'tenant';

    public const TABLE = 'tenant_quota_state';

    private const STATE_ID = 1;

    /**
     * Future callers must open one transaction on the selected tenant database
     * and route every active-state write through the same guard. Let any
     * exception escape that transaction so Laravel rolls it back.
     *
     * The callback may mutate the named resource only on the given connection.
     * It must not manage transactions. Plan templates and pending central
     * subscription snapshots do not reach this guard.
     *
     * @template T
     *
     * @param  Closure(Connection): T  $mutation
     * @return T
     */
    public function transition(
        Connection $tenant,
        TenantQuotaResource $resource,
        string|int $recordId,
        bool $willBeActive,
        Closure $mutation,
    ): mixed {
        $this->assertScope($tenant);
        if ((string) $recordId === '') {
            throw new LogicException('A stable tenant resource identifier is required.');
        }

        $state = $tenant->table(self::TABLE)->where('id', self::STATE_ID);

        // SQLite ignores SELECT FOR UPDATE, so acquire a write lock first. The
        // id=id update changes no lease state and makes legacy serialization
        // compatible with any later publisher of the active quota projection.
        (clone $state)->update(['id' => self::STATE_ID]);
        $row = $state->lockForUpdate()->first(['active_quota_policy']);
        if ($row === null) {
            throw new LogicException('Tenant quota state is not initialized.');
        }

        $record = $tenant->table($resource->value)->where('id', $recordId);
        if ($willBeActive && $row->active_quota_policy !== null && ! $this->isActive($record->lockForUpdate()->first(['is_active']))) {
            $limit = TenantActiveQuotaPolicy::fromStorage($row->active_quota_policy)->limit($resource);

            // This is a locking/current read, not COUNT over a possibly stale
            // REPEATABLE READ snapshot. Find only the threshold row.
            $atCapacity = $limit === 0 || $tenant->table($resource->value)
                ->where('is_active', true)
                ->orderBy('id')
                ->offset($limit - 1)
                ->lockForUpdate()
                ->first(['id']) !== null;

            if ($atCapacity) {
                throw new TenantQuotaCapacityExceeded($resource, $limit);
            }
        }

        $result = $mutation($tenant);

        $this->assertScope($tenant);
        if ($this->isActive($record->lockForUpdate()->first(['is_active'])) !== $willBeActive) {
            throw new LogicException('Tenant quota mutation did not produce the declared resource state.');
        }

        return $result;
    }

    private function assertScope(Connection $tenant): void
    {
        if ($tenant->getName() !== self::CONNECTION || $tenant->transactionLevel() !== 1) {
            throw new LogicException('Tenant quota changes require one outer transaction on the named tenant connection.');
        }
    }

    private function isActive(?object $record): bool
    {
        return $record !== null && (bool) $record->is_active;
    }
}
