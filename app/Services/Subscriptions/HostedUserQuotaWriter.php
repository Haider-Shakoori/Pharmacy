<?php

namespace App\Services\Subscriptions;

use App\Models\User;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class HostedUserQuotaWriter
{
    public function __construct(
        private TenantQuotaGuard $guard,
        private HostedQuotaWritePath $writePath,
    ) {}

    public function create(array $attributes, array $roleIds, ?array $branchIds = null): User
    {
        $save = function (?Connection $tenant = null) use ($attributes, $roleIds, $branchIds): User {
            $model = new User;
            if ($tenant !== null) {
                $model->setConnection($tenant->getName());
            }

            $user = $model->newInstance($attributes);
            $this->applyBranchMode($user, $attributes, $branchIds);
            $user->save();
            $this->syncBranches($user, $attributes, $branchIds);
            $this->syncRoles($user, $roleIds, true);

            return $user;
        };

        try {
            return $this->writePath->run(
                fn (): User => $branchIds === null ? $save() : (new User)->getConnection()->transaction($save),
                fn (Connection $tenant): User => $this->withinQuotaTransaction($tenant, fn (): User => $this->guard->create(
                    $tenant, TenantQuotaResource::User, (bool) $attributes['is_active'], $save,
                )),
            );
        } catch (TenantQuotaCapacityExceeded $exception) {
            throw ValidationException::withMessages(['is_active' => $exception->getMessage()]);
        }
    }

    public function update(User $user, array $attributes, array $roleIds, bool $touchAfterRoles = true, ?array $branchIds = null): void
    {
        $save = function (?Connection $tenant = null) use ($user, $attributes, $roleIds, $touchAfterRoles, $branchIds): void {
            // Re-read under the quota lock so an older Eloquent state does not
            // suppress a newly required active/inactive update.
            $record = $tenant === null ? $user : $user->newQuery()->lockForUpdate()->findOrFail($user->getKey());
            $record->fill($attributes);
            $this->applyBranchMode($record, $attributes, $branchIds);
            $record->save();
            $this->syncBranches($record, $attributes, $branchIds);
            $this->syncRoles($record, $roleIds, $touchAfterRoles);
        };

        try {
            $this->writePath->run(
                fn () => $branchIds === null ? $save() : $user->getConnection()->transaction($save),
                function (Connection $tenant) use ($user, $attributes, $save): void {
                    if ($user->getConnection() !== $tenant) {
                        throw new LogicException('Hosted user quota changes require a user on the selected tenant connection.');
                    }
                    $this->withinQuotaTransaction($tenant, function () use ($tenant, $user, $attributes, $save): void {
                        $this->guard->transition(
                            $tenant, TenantQuotaResource::User, $user->getKey(), (bool) $attributes['is_active'], $save,
                        );
                    });
                },
            );
        } catch (TenantQuotaCapacityExceeded $exception) {
            throw ValidationException::withMessages(['is_active' => $exception->getMessage()]);
        }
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

    private function applyBranchMode(User $user, array $attributes, ?array $branchIds): void
    {
        if ($branchIds === null) {
            if (array_key_exists('branch_access_restricted', $attributes)) {
                throw new LogicException('Branch changes require an explicit assignment.');
            }

            return;
        }

        $restricted = (bool) ($attributes['branch_access_restricted'] ?? false);
        if ($restricted && $branchIds === []) {
            throw ValidationException::withMessages(['branch_ids' => 'Select at least one active branch.']);
        }
        $user->forceFill([
            'branch_access_mode' => $restricted ? 'assigned' : 'all',
            'branch_access_restricted' => $restricted,
        ]);
    }

    private function syncBranches(User $user, array $attributes, ?array $branchIds): void
    {
        if ($branchIds !== null) {
            $user->branches()->sync((bool) ($attributes['branch_access_restricted'] ?? false) ? $branchIds : []);
        }
    }

    private function syncRoles(User $user, array $roleIds, bool $touch): void
    {
        $user->roles()->sync($roleIds);
        if ($touch) {
            $user->touch();
        }
    }
}
