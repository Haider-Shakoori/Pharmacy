<?php

namespace App\Services\Branches;

use App\Models\Branch;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Draft assignments only. Do not expose live restriction controls until
 * all web/API/client paths enforce BranchAccessPolicy.
 */
final class BranchAssignmentService
{
    public function __construct(private readonly TenantContext $context) {}

    public function saveDraft(User $administrator, User $target, string $mode, array $branchIds): void
    {
        $this->context->tenant();
        DB::transaction(function () use ($administrator, $target, $mode, $branchIds): void {
            $actor = User::query()->findOrFail($administrator->getKey());
            if (! $actor->is_active || ! $actor->hasPermission('users.manage') || ! $actor->hasPermission('branches.assign_users') || $actor->branch_access_mode !== 'all') {
                throw new AuthorizationException('Only a pharmacy-wide user administrator can prepare branch assignments.');
            }

            $user = User::query()->lockForUpdate()->findOrFail($target->getKey());
            $ids = array_values(array_unique($branchIds));
            if (! in_array($mode, ['all', 'assigned'], true)
                || ($mode === 'assigned' && ($ids === [] || $actor->is($user)))
                || ($mode === 'all' && $ids !== [])
                || Branch::query()->whereIn('id', $ids)->where('is_active', true)->count() !== count($ids)) {
                throw ValidationException::withMessages(['branch_ids' => 'Choose valid active branches or pharmacy-wide access. You cannot restrict your own administrator account.']);
            }

            if ($mode === 'all' && ! $actor->hasPermission('branches.assign_all')) {
                throw new AuthorizationException('All-branch assignment permission is required.');
            }
            DB::table('branch_assignment_drafts')->updateOrInsert(['user_id' => $user->id], [
                'mode' => $mode, 'branch_ids' => json_encode($ids, JSON_THROW_ON_ERROR),
                'prepared_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }
}
