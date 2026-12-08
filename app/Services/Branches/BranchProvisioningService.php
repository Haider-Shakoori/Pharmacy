<?php

namespace App\Services\Branches;

use App\Models\Branch;
use App\Models\Plan;
use App\Services\Inventory\HostedBranchProvisioner;
use App\Services\Subscriptions\TenantActiveQuotaPolicy;
use App\Services\Subscriptions\TenantQuotaGuard;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use LogicException;

final class BranchProvisioningService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly HostedBranchProvisioner $hosted,
    ) {}

    /** A display hint only; the guarded mutation decides capacity. */
    public function allowance(): array
    {
        $tenant = DB::connection('tenant');
        $policy = $tenant->getSchemaBuilder()->hasTable(TenantQuotaGuard::TABLE)
            ? TenantActiveQuotaPolicy::fromStorage($tenant->table(TenantQuotaGuard::TABLE)->where('id', 1)->value('active_quota_policy'))
            : null;
        if ($policy !== null) {
            return ['limit' => $policy->maxBranches, 'active_only' => true];
        }

        return ['limit' => $this->legacyLimit(), 'active_only' => false];
    }

    public function limit(): int
    {
        return $this->allowance()['limit'];
    }

    public function usage(): int
    {
        return Branch::query()->when($this->allowance()['active_only'], fn ($query) => $query->where('is_active', true))->count();
    }

    private function legacyLimit(): int
    {
        return max(0, (int) ($this->context->tenant()->subscription()->with('plan')->first()?->plan?->max_branches ?? 0));
    }

    public function create(array $data): Branch
    {
        $tenant = $this->context->tenant();
        $central = DB::connection('central');
        $legacyEnvelope = function (Closure $operation) use ($tenant, $central): Branch {
            $locked = function () use ($tenant, $operation): Branch {
                // Lock the legacy plan before the quota writer locks tenant rows.
                $subscription = $tenant->subscription()->lockForUpdate()->first();
                if ($subscription !== null) {
                    Plan::query()->lockForUpdate()->find($subscription->plan_id);
                }

                return $operation();
            };
            if (DB::connection('tenant')->transactionLevel() !== 0) {
                throw new LogicException('Legacy branch provisioning requires central locks before tenant locks.');
            }

            return $central->transactionLevel() === 0 ? $central->transaction($locked) : $locked();
        };

        // Let the quota writer acquire the released successor scope first.
        // The legacy envelope is only used when no such scope was acquired.
        return $this->hosted->createWithMainStock($data,
            function (Connection $local) use ($tenant, $central): void {
                if ($central->transactionLevel() === 0) {
                    throw new LogicException('Legacy branch capacity requires the central transaction.');
                }
                $subscription = $tenant->subscription()->lockForUpdate()->first();
                $plan = $subscription ? Plan::query()->lockForUpdate()->find($subscription->plan_id) : null;
                $limit = max(0, (int) ($plan?->max_branches ?? 0));
                if ($limit === 0 || Branch::on($local->getName())->lockForUpdate()->get(['id'])->count() >= $limit) {
                    abort(403, 'Your subscription does not allow another branch.');
                }
            },
            $legacyEnvelope,
        );
    }
}
