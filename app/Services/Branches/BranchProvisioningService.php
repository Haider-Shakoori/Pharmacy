<?php

namespace App\Services\Branches;

use App\Models\Branch;
use App\Services\Inventory\HostedBranchProvisioner;
use App\Services\Subscriptions\TenantActiveQuotaPolicy;
use App\Services\Subscriptions\TenantQuotaGuard;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

final class BranchProvisioningService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly HostedBranchProvisioner $hosted,
    ) {}

    private function projection(): ?TenantActiveQuotaPolicy
    {
        $tenant = DB::connection('tenant');
        if (! $tenant->getSchemaBuilder()->hasTable(TenantQuotaGuard::TABLE)) {
            return null;
        }

        return TenantActiveQuotaPolicy::fromStorage($tenant->table(TenantQuotaGuard::TABLE)
            ->where('id', 1)->value('active_quota_policy'));
    }

    private function legacyLimit(): int
    {
        return max(0, (int) ($this->context->tenant()->subscription()->with('plan')->first()?->plan?->max_branches ?? 0));
    }

    public function limit(): int
    {
        return $this->projection()?->maxBranches ?? $this->legacyLimit();
    }

    public function usage(): int
    {
        return Branch::query()->when($this->projection() !== null, fn ($query) => $query->where('is_active', true))->count();
    }

    public function create(array $data): Branch
    {
        // The hosted write path checks released authority/holds and serializes
        // creation under the tenant quota mutex. Legacy plan limits are an
        // additional compatibility check only for a NULL quota projection.
        return $this->hosted->createWithMainStock($data, function (Connection $tenant): void {
            $limit = $this->legacyLimit();
            if ($limit === 0 || $tenant->table('branches')->lockForUpdate()->get(['id'])->count() >= $limit) {
                abort(403, 'Your subscription does not allow another branch.');
            }
        });
    }
}
