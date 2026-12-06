<?php

namespace App\Services\Branches;

use App\Models\Branch;
use App\Models\Plan;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BranchProvisioningService
{
    public function __construct(private readonly TenantContext $context) {}

    public function limit(): int
    {
        return max(0, (int) ($this->context->tenant()->subscription()->with('plan')->first()?->plan?->max_branches ?? 0));
    }

    public function create(array $data): Branch
    {
        $tenant = $this->context->tenant();

        // Serialize plan changes and branch provisioning on the plan row.
        // The tenant database transaction locks the existing default branch,
        // which serializes competing branch-create requests for this tenant.
        return DB::connection('central')->transaction(function () use ($tenant, $data): Branch {
            $subscription = $tenant->subscription()->lockForUpdate()->first();
            $plan = $subscription ? Plan::query()->lockForUpdate()->find($subscription->plan_id) : null;
            $limit = max(0, (int) ($plan?->max_branches ?? 0));

            return DB::connection('tenant')->transaction(function () use ($limit, $data): Branch {
                $main = Branch::query()->where('code', 'MAIN')->lockForUpdate()->first();
                if (! $main) {
                    throw ValidationException::withMessages(['branch' => 'The main branch must be provisioned first.']);
                }
                // Count all existing branches, including inactive ones.
                if ($limit === 0 || Branch::query()->lockForUpdate()->get(['id'])->count() >= $limit) {
                    abort(403, 'Your subscription does not allow another branch.');
                }
                $branch = Branch::query()->create([
                    'code' => $data['code'],
                    'name' => $data['name'],
                    'address' => $data['address'] ?? null,
                    'is_default' => false,
                    'is_active' => true,
                ]);
                $branch->locations()->create([
                    'code' => 'MAIN',
                    'name' => 'Main Stock',
                    'kind' => 'store',
                    // Preserve the tenant-wide default stock location.
                    'is_default' => false,
                    'is_active' => true,
                ]);

                return $branch;
            });
        });
    }
}
