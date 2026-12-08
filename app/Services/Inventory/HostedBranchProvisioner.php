<?php

namespace App\Services\Inventory;

use App\Models\Branch;
use App\Models\StockLocation;
use App\Services\Subscriptions\HostedQuotaWritePath;
use App\Services\Subscriptions\ReleasedPolicyExecutionScope;
use App\Services\Subscriptions\TenantQuotaGuard;
use App\Services\Subscriptions\TenantQuotaResource;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

final class HostedBranchProvisioner
{
    private const MAIN = 'MAIN';

    public function __construct(
        private readonly TenantQuotaGuard $quotas,
        private readonly HostedQuotaWritePath $writePath,
    ) {}

    public function create(array $attributes): Branch
    {
        $attributes = [
            ...$attributes,
            'is_default' => false,
            'is_active' => true,
        ];

        return $this->writePath->run(
            fn (): Branch => Branch::query()->create($attributes),
            fn (Connection $tenant): Branch => $this->within($tenant, fn (): Branch => $this->quotas->create(
                $tenant,
                TenantQuotaResource::Branch,
                true,
                fn (): Branch => $this->branches($tenant)->create($attributes),
            )),
        );
    }

    /** Web branch provisioning adds a non-default MAIN location atomically. */
    public function createWithMainStock(array $attributes, Closure $legacyCapacity, ?Closure $legacyEnvelope = null): Branch
    {
        $attributes = [...$attributes, 'is_default' => false, 'is_active' => true];
        $create = function (Connection $tenant, bool $legacy) use ($attributes, $legacyCapacity): Branch {
            $main = $this->branches($tenant)->where('code', self::MAIN)->lockForUpdate()->first();
            if ($main === null) {
                throw ValidationException::withMessages(['branch' => 'The main branch must be provisioned first.']);
            }
            if ($legacy) {
                $legacyCapacity($tenant);
            }
            $branch = $this->branches($tenant)->create($attributes);
            StockLocation::on($tenant->getName())->create([
                'branch_id' => $branch->id, 'code' => self::MAIN, 'name' => 'Main Stock', 'kind' => 'store',
                'is_default' => false, 'is_active' => true,
            ]);

            return $branch;
        };

        return $this->writePath->run(
            function () use ($create): Branch {
                $tenant = DB::connection('tenant');

                return $this->within($tenant, fn (): Branch => $create($tenant, true));
            },
            fn (Connection $tenant): Branch => $this->within($tenant, fn (): Branch => $this->quotas->create(
                $tenant, TenantQuotaResource::Branch, true,
                function () use ($tenant, $create): Branch {
                    $scope = app(ReleasedPolicyExecutionScope::class);
                    $hasReleased = $scope->hasTenant($tenant, app(TenantContext::class)->id());
                    $policy = $tenant->table(TenantQuotaGuard::TABLE)->where('id', 1)->lockForUpdate()->value('active_quota_policy');

                    return $create($tenant, ! $hasReleased && $policy === null);
                },
            )),
            $legacyEnvelope,
        );
    }

    public function setActive(Branch $branch, bool $active): void
    {
        $this->writePath->run(
            static fn () => throw new LogicException('Branch status changes require initialized tenant quota state.'),
            fn (Connection $tenant) => $this->within($tenant, fn () => $this->transitionBranch($tenant, $branch, $active)),
        );
    }

    private function transitionBranch(Connection $tenant, Branch $branch, bool $active): void
    {
        $this->quotas->transition($tenant, TenantQuotaResource::Branch, $branch->getKey(), $active,
            function () use ($tenant, $branch, $active): void {
                $current = $this->branches($tenant)->lockForUpdate()->findOrFail($branch->getKey());
                if ($current->is_active === $active) {
                    return;
                }
                if (! $active && ($current->is_default || $current->code === self::MAIN
                    || $tenant->table('product_batches')->where('branch_id', $current->id)
                        ->where('available_quantity', '<>', 0)->lockForUpdate()->first(['id']) !== null)) {
                    throw ValidationException::withMessages([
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
    }

    /**
     * An existing MAIN remains even if policy capacity was reduced. Only
     * adding a new active branch consumes capacity.
     */
    public function ensureMainStock(?Connection $tenant = null): StockLocation
    {
        if ($tenant === null) {
            return $this->writePath->run(
                static fn () => throw new LogicException('Default stock requires initialized tenant quota state.'),
                fn (Connection $connection): StockLocation => $this->ensureMainStock($connection),
            );
        }

        return $this->within($tenant, function () use ($tenant): StockLocation {
            $branch = $this->quotas->findOrCreate(
                $tenant,
                TenantQuotaResource::Branch,
                true,
                fn (): ?Branch => $this->branches($tenant)->where('code', self::MAIN)->lockForUpdate()->first(),
                fn (): Branch => $this->branches($tenant)->create([
                    'code' => self::MAIN, 'name' => 'Main Branch', 'is_default' => true, 'is_active' => true,
                ]),
            );

            return $this->mainStockFor($tenant, $branch);
        });
    }

    private function within(Connection $tenant, Closure $operation): mixed
    {
        return match ($tenant->transactionLevel()) {
            0 => $tenant->transaction($operation, attempts: 3),
            1 => $operation(),
            default => throw new LogicException('Branch changes require the outer quota transaction.'),
        };
    }

    /** @return Builder<Branch> */
    private function branches(Connection $tenant): Builder
    {
        return Branch::on($tenant->getName());
    }

    private function mainStockFor(Connection $tenant, Branch $branch): StockLocation
    {
        $locations = StockLocation::on($tenant->getName());
        $identity = ['branch_id' => $branch->id, 'code' => self::MAIN];
        $existing = (clone $locations)->where($identity)->lockForUpdate()->first();
        if ($existing !== null) {
            return $existing;
        }
        if (! $branch->is_active) {
            throw new LogicException('Cannot provision active stock for an inactive default branch.');
        }

        return $locations->create([
            ...$identity, 'name' => 'Main Stock', 'kind' => 'store', 'is_default' => true, 'is_active' => true,
        ]);
    }
}
