<?php

namespace App\Services\Branches;

use App\Models\User;
use App\Services\Sync\SyncAccessContext;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * One server-side scope calculation for authenticated web and sync principals.
 * A preview describes access assignments; it is not an offline authorization grant.
 */
final class BranchScopeService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly BranchAccessPolicy $policy,
    ) {}

    public function forSession(SyncAccessContext $session): array
    {
        return $this->context->run(
            $session->tenant,
            fn (): array => $this->forUser($session->userId),
        );
    }

    /**
     * The caller must supply the authenticated tenant-local user ID,
     * never an arbitrary ID supplied by the client.
     */
    public function forUser(int $authenticatedUserId): array
    {
        $tenantId = $this->context->id();

        return DB::connection('tenant')->transaction(function () use ($tenantId, $authenticatedUserId): array {
            $user = User::query()->whereKey($authenticatedUserId)->where('is_active', true)->lockForUpdate()->first();
            if ($user === null) {
                throw new AuthorizationException('The authenticated pharmacy user is not active.');
            }
            $user->load('roles.permissions');
            $branches = $this->policy->branches($user)->orderBy('id')->get(['id', 'code', 'name']);
            $locations = $this->policy->locations($user)->orderBy('id')->get(['id', 'branch_id', 'code', 'name', 'kind']);
            $permissions = $user->roles->flatMap(fn ($role) => $role->permissions->pluck('code'))->unique()->sort()->values()->all();
            $scope = [
                'schema_version' => 1,
                'tenant_id' => $tenantId,
                'user_id' => (string) $user->id,
                'mode' => $user->branch_access_mode,
                'branch_ids' => $branches->pluck('id')->all(),
                'location_ids' => $locations->pluck('id')->all(),
                'permissions' => $permissions,
            ];

            // A published assignment must invalidate older scopes even if a later
            // publication restores exactly the same branches and permissions.
            // Keep the original digest for users with no publication history.
            $publication = DB::table('branch_assignment_publications')->where('user_id', $user->id)->max('id');
            $revisionInput = $publication === null ? $scope : [...$scope, 'assignment_publication_id' => (string) $publication];

            return [
                ...$scope,
                'revision' => hash('sha256', json_encode($revisionInput, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
                'branches' => $branches->toArray(),
                'locations' => $locations->toArray(),
                'enforcement' => 'preview_only',
                'offline_authorized' => false,
            ];
        });
    }

    /**
     * Recalculate against current data rather than trusting a cached scope.
     * Future mutations must also authorize their operation permission and
     * use the appropriate resource/location policy in the same transaction.
     */
    public function assertCurrentLocation(int $authenticatedUserId, string $revision, string $locationId): void
    {
        $current = $this->forUser($authenticatedUserId);
        if (! hash_equals($current['revision'], $revision)) {
            throw new AuthorizationException('Branch access changed. Refresh your branch scope.');
        }
        if (! in_array($locationId, $current['location_ids'], true)) {
            throw new AuthorizationException('The stock location is outside your branch scope.');
        }
    }
}
