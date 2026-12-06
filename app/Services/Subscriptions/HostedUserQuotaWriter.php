<?php

namespace App\Services\Subscriptions;

use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class HostedUserQuotaWriter
{
    public function __construct(
        private TenantQuotaGuard $guard,
        private TenantContext $tenants,
    ) {}

    public function create(array $attributes, array $roleIds): User
    {
        $save = function (?Connection $tenant = null) use ($attributes, $roleIds): User {
            $model = new User;
            if ($tenant !== null) {
                $model->setConnection($tenant->getName());
            }

            $user = $model->newQuery()->create($attributes);
            $this->syncRoles($user, $roleIds, true);

            return $user;
        };

        if (! $this->quotaEnabled()) {
            return $save();
        }

        $tenant = $this->tenantConnection();

        try {
            return $this->withinQuotaTransaction($tenant, fn (): User => $this->guard->create(
                $tenant, TenantQuotaResource::User, (bool) $attributes['is_active'], $save,
            ));
        } catch (TenantQuotaCapacityExceeded $exception) {
            throw ValidationException::withMessages(['is_active' => $exception->getMessage()]);
        }
    }

    public function update(User $user, array $attributes, array $roleIds, bool $touchAfterRoles = true): void
    {
        $save = function (?Connection $tenant = null) use ($user, $attributes, $roleIds, $touchAfterRoles): void {
            // Re-read under the quota lock so an older Eloquent state does not
            // suppress a newly required active/inactive update.
            $record = $tenant === null ? $user : $user->newQuery()->lockForUpdate()->findOrFail($user->getKey());
            $record->update($attributes);
            $this->syncRoles($record, $roleIds, $touchAfterRoles);
        };

        if (! $this->quotaEnabled()) {
            $save();

            return;
        }

        $tenant = $this->tenantConnection();
        if ($user->getConnection() !== $tenant) {
            throw new LogicException('Hosted user quota changes require a user on the selected tenant connection.');
        }

        try {
            $this->withinQuotaTransaction($tenant, function () use ($tenant, $user, $attributes, $save): void {
                $this->guard->transition(
                    $tenant, TenantQuotaResource::User, $user->getKey(), (bool) $attributes['is_active'], $save,
                );
            });
        } catch (TenantQuotaCapacityExceeded $exception) {
            throw ValidationException::withMessages(['is_active' => $exception->getMessage()]);
        }
    }

    private function quotaEnabled(): bool
    {
        return config('tenant_quotas.enabled', false) || ($this->tenants->has()
            && app(ReleasedPolicyExecutionScope::class)->hasTenant(DB::connection('tenant'), $this->tenants->id()));
    }

    private function tenantConnection(): Connection
    {
        if (! $this->tenants->has()) {
            throw new LogicException('Hosted user quota changes require an active tenant context.');
        }

        return DB::connection(TenantQuotaGuard::CONNECTION);
    }

    /**
     * An existing transaction owns rollback; the exception must reach it.
     */
    private function withinQuotaTransaction(Connection $tenant, Closure $mutation): mixed
    {
        return match ($tenant->transactionLevel()) {
            0 => $tenant->transaction($mutation),
            1 => $mutation(),
            default => throw new LogicException('Hosted user quota changes cannot run in a nested transaction.'),
        };
    }

    private function syncRoles(User $user, array $roleIds, bool $touch): void
    {
        $user->roles()->sync($roleIds);
        if ($touch) {
            $user->touch();
        }
    }
}
