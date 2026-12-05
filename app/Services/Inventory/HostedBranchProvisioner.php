<?php

namespace App\Services\Inventory;

use App\Models\Branch;
use App\Models\StockLocation;
use App\Services\Subscriptions\TenantQuotaCapacityExceeded;
use App\Services\Subscriptions\TenantQuotaGuard;
use App\Services\Subscriptions\TenantQuotaResource;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class HostedBranchProvisioner
{
    private const MAIN = 'MAIN';

    public function __construct(
        private readonly TenantQuotaGuard $quotas,
        private readonly TenantContext $tenantContext,
    ) {}

    public function create(array $attributes): Branch
    {
        $attributes = [
            ...$attributes,
            'is_default' => false,
            'is_active' => true,
        ];

        if (! config('tenant_quotas.enabled', false)) {
            return Branch::query()->create($attributes);
        }

        $tenant = $this->connection();

        return $tenant->transaction(fn (): Branch => $this->quotas->create(
            $tenant,
            TenantQuotaResource::Branch,
            true,
            fn (): Branch => $this->branches($tenant)->create($attributes),
        ), attempts: 3);
    }

    /**
     * An existing MAIN remains even if policy capacity was reduced. Only
     * adding a new active branch consumes capacity.
     */
    public function ensureMainStock(): StockLocation
    {
        $tenant = $this->connection();

        $existing = $this->branches($tenant)->where('code', self::MAIN)->first();
        if ($existing !== null) {
            return $tenant->transaction(fn (): StockLocation => $this->mainStockFor($tenant, $existing), attempts: 3);
        }

        try {
            return $tenant->transaction(function () use ($tenant): StockLocation {
                $branch = $this->quotas->create(
                    $tenant,
                    TenantQuotaResource::Branch,
                    true,
                    fn (): Branch => $this->branches($tenant)->firstOrCreate(
                        ['code' => self::MAIN],
                        ['name' => 'Main Branch', 'is_default' => true, 'is_active' => true],
                    ),
                );

                return $this->mainStockFor($tenant, $branch);
            }, attempts: 3);
        } catch (TenantQuotaCapacityExceeded $exception) {
            // A concurrent provisioner may already have committed the exact
            // MAIN branch. Reuse it without increasing active occupancy.
            $existing = $this->branches($tenant)->where('code', self::MAIN)->first();
            if ($existing === null) {
                throw $exception;
            }

            return $tenant->transaction(fn (): StockLocation => $this->mainStockFor($tenant, $existing), attempts: 3);
        }
    }

    private function connection(): Connection
    {
        $this->tenantContext->tenant();

        return DB::connection(TenantQuotaGuard::CONNECTION);
    }

    /** @return Builder<Branch> */
    private function branches(Connection $tenant): Builder
    {
        return Branch::on($tenant->getName());
    }

    private function mainStockFor(Connection $tenant, Branch $branch): StockLocation
    {
        return StockLocation::on($tenant->getName())->firstOrCreate(
            ['branch_id' => $branch->id, 'code' => self::MAIN],
            ['name' => 'Main Stock', 'kind' => 'store', 'is_default' => true, 'is_active' => true],
        );
    }
}
