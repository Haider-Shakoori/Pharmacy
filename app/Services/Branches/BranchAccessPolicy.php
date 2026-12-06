<?php

namespace App\Services\Branches;

use App\Models\Branch;
use App\Models\StockLocation;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tenant-local policy for upcoming branch-scoped endpoints.
 *
 * This policy is deliberately not a global Eloquent scope. Existing sync,
 * reporting and desktop paths must be audited before activating assignments.
 */
final class BranchAccessPolicy
{
    public function __construct(private readonly TenantContext $context) {}

    public function branches(User $user): Builder
    {
        $this->context->tenant();
        $query = Branch::query()->where('is_active', true);
        if (! $user->is_active) {
            return $query->whereRaw('1 = 0');
        }

        return match ($user->branch_access_mode) {
            'all' => $query,
            'assigned' => $query->whereIn('id', $user->branches()->select('branches.id')),
            default => $query->whereRaw('1 = 0'),
        };
    }

    public function locations(User $user): Builder
    {
        return StockLocation::query()->where('is_active', true)
            ->whereIn('branch_id', $this->branches($user)->select('id'));
    }

    public function assertLocation(User $user, string $locationId): void
    {
        if (! $this->locations($user)->whereKey($locationId)->exists()) {
            throw new AuthorizationException('This user is not assigned to the requested stock location.');
        }
    }
}
