<?php

namespace App\Services\Branches;

use App\Models\Branch;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class BranchAssignmentService
{
    public function __construct(private readonly TenantContext $context) {}

    public function saveDraft(User $administrator, User $target, string $mode, array $branchIds): void
    {
        $this->context->tenant();
        DB::transaction(function () use ($administrator, $target, $mode, $branchIds): void {
            [$actor, $user] = $this->lockUsers($administrator, $target);
            $ids = $this->validateAssignment($actor, $user, $mode, $branchIds);
            DB::table('branch_assignment_drafts')->updateOrInsert(['user_id' => $user->id], [
                'mode' => $mode,
                'branch_ids' => json_encode($ids, JSON_THROW_ON_ERROR),
                'prepared_by' => $actor->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }, 3);
    }

    public static function draftDigest(object $draft): string
    {
        return hash('sha256', json_encode([
            (string) $draft->user_id, $draft->mode,
            json_decode($draft->branch_ids, true, 512, JSON_THROW_ON_ERROR),
            (string) $draft->prepared_by, (string) $draft->updated_at,
        ], JSON_THROW_ON_ERROR));
    }

    public function publish(User $administrator, User $target, string $reviewedDigest): void
    {
        abort_unless(config('pharmacy.branch_management.live_assignment_publication') === true, 403);
        $this->context->tenant();
        DB::transaction(function () use ($administrator, $target, $reviewedDigest): void {
            [$actor, $user] = $this->lockUsers($administrator, $target);
            $draft = DB::table('branch_assignment_drafts')->where('user_id', $user->id)->lockForUpdate()->first();
            abort_unless($draft !== null && hash_equals(self::draftDigest($draft), $reviewedDigest), 409, 'Review the current draft before publishing.');
            $ids = $this->validateAssignment($actor, $user, $draft->mode, json_decode($draft->branch_ids, true, 512, JSON_THROW_ON_ERROR));
            $beforeIds = $user->branches()->orderBy('branches.id')->pluck('branches.id')->all();
            $beforeMode = $user->branch_access_mode;
            $user->forceFill(['branch_access_mode' => $draft->mode])->save();
            $user->branches()->sync($ids);

            // Preserve compatibility with the previous deployed schema.
            if (Schema::hasColumn('users', 'branch_access_restricted')) {
                DB::table('users')->where('id', $user->id)->update(['branch_access_restricted' => $draft->mode === 'assigned']);
            }

            DB::table('branch_assignment_publications')->insert([
                'user_id' => $user->id,
                'published_by' => $actor->id,
                'prepared_by' => $draft->prepared_by,
                'before_mode' => $beforeMode,
                'before_branch_ids' => json_encode($beforeIds, JSON_THROW_ON_ERROR),
                'after_mode' => $draft->mode,
                'after_branch_ids' => json_encode($ids, JSON_THROW_ON_ERROR),
                'draft_digest' => $reviewedDigest,
                'created_at' => now(),
            ]);
            DB::table('branch_assignment_drafts')->where('user_id', $user->id)->delete();
        }, 3);
    }

    private function lockUsers(User $administrator, User $target): array
    {
        $users = User::query()->whereIn('id', [$administrator->getKey(), $target->getKey()])
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $actor = $users->get($administrator->getKey());
        $user = $users->get($target->getKey());
        if (! $actor || ! $user || ! $actor->is_active || ! $actor->hasPermission('users.manage') || $actor->branch_access_mode !== 'all') {
            throw new AuthorizationException('Only a pharmacy-wide user administrator can manage branch assignments.');
        }

        return [$actor, $user];
    }

    private function validateAssignment(User $actor, User $user, string $mode, array $branchIds): array
    {
        $ids = array_values(array_unique($branchIds));
        sort($ids, SORT_STRING);
        if (! in_array($mode, ['all', 'assigned'], true)
            || count($ids) > 1000
            || ($mode === 'assigned' && ($ids === [] || $actor->is($user)))
            || ($mode === 'all' && $ids !== [])
            || Branch::query()->whereIn('id', $ids)->where('is_active', true)->orderBy('id')->lockForUpdate()->get(['id'])->count() !== count($ids)) {
            throw ValidationException::withMessages(['branch_ids' => 'Choose valid active branches or pharmacy-wide access. You cannot restrict your own administrator account.']);
        }

        return $ids;
    }
}
