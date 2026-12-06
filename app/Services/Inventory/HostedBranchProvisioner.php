<?php

namespace App\Services\Inventory;

use App\Models\Branch;
use App\Models\StockLocation;
use App\Services\Subscriptions\TenantQuotaCapacityExceeded;
use App\Services\Subscriptions\TenantQuotaGuard;
use App\Services\Subscriptions\ReleasedPolicyExecutionScope;
use Closure;
use LogicException;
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

        if (! config('tenant_quotas.enabled', false) && ! app(ReleasedPolicyExecutionScope::class)
            ->hasTenant($this->connection(), $this->tenantContext->id())) {
            return Branch::query()->create($attributes);
        }

        $tenant = $this->connection();

        return $this->within($tenant, fn (): Branch => $this->quotas->create(
            $tenant,
            TenantQuotaResource::Branch,
            true,
            fn (): Branch => $this->branches($tenant)->create($attributes),
        ));
    }

    public function setActive(Branch $branch, bool $active): void
    {
        $tenant = $this->connection();
        $this->within($tenant, function () use ($tenant, $branch, $active): void {
            $this->quotas->transition($tenant, TenantQuotaResource::Branch, $branch->getKey(), $active,
                function () use ($tenant, $branch, $active): void {
                    $current = $this->branches($tenant)->lockForUpdate()->findOrFail($branch->getKey());
                    if ($current->is_active === $active) {
                        return;
                    }
                    if (! $active && ($current->is_default || $current->code === self::MAIN
                        || $tenant->table('product_batches')->where('branch_id', $current->id)
                            ->where('available_quantity', '<>', 0)->lockForUpdate()->first(['id']) !== null)) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'branch' => 'The main branch or a branch with stock cannot be deactivated.',
                        ]);
                    }
                    $current->update(['is_active' => $active]);
                    $locations = StockLocation::on($tenant->getName())->where('branch_id', $current->id);
                    if ($active) {
                        // A previously inactive location stays inactive unless
                        // explicitly reopened. MAIN is the standard exception.
                        $locations->where('code', self::MAIN)->update(['is_active' => true]);
                    } else {
                        $locations->update(['is_active' => false]);
                    }
                });
        });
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
            return $this->within($tenant, fn (): StockLocation => $this->mainStockFor($tenant, $existing));
        }

        try {
            return $this->within($tenant, function () use ($tenant): StockLocation {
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
            });
        } catch (TenantQuotaCapacityExceeded $exception) {
            // A concurrent provisioner may already have committed the exact
            // MAIN branch. Reuse it without increasing active occupancy.
            $existing = $this->branches($tenant)->where('code', self::MAIN)->first();
            if ($existing === null) {
                throw $exception;
            }

            return $this->within($tenant, fn (): StockLocation => $this->mainStockFor($tenant, $existing));
        }
    }

    private function within(Connection $tenant, Closure $operation): mixed
    {
        return match ($tenant->transactionLevel()) {
            0 => $tenant->transaction($operation, attempts: 3),
            1 => $operation(),
            default => throw new LogicException('Branch changes require the outer quota transaction.'),
        };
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
