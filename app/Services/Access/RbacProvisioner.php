<?php

namespace App\Services\Access;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Subscriptions\HostedQuotaWritePath;
use App\Services\Subscriptions\TenantQuotaGuard;
use App\Services\Subscriptions\TenantQuotaResource;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

class RbacProvisioner
{
    public const PERMISSIONS = [
        'dashboard.view' => 'View dashboard',
        'branches.view' => 'View branches and stock locations',
        'branches.create' => 'Create branches within subscription limits',
        'branches.edit' => 'Edit branch details',
        'branches.deactivate' => 'Activate or deactivate empty branches',
        'branches.assign_users' => 'Assign users to selected branches',
        'branches.manage_locations' => 'Create branch stock locations',
        'branches.assign_all' => 'Grant all-branch access to users',
        'users.manage' => 'Manage pharmacy users',
        'roles.manage' => 'Manage roles and permissions',
        'medicines.manage' => 'Manage medicines',
        'inventory.manage' => 'View and manage inventory',
        'inventory.adjust' => 'Post inventory adjustments',
        'inventory.status' => 'Quarantine recall or release batches',
        'transfers.request' => 'Request branch stock transfers',
        'transfers.approve' => 'Approve or cancel branch stock transfers',
        'transfers.dispatch' => 'Dispatch branch stock transfers',
        'transfers.receive' => 'Receive branch stock transfers',
        'purchases.manage' => 'Prepare suppliers and purchases',
        'purchases.approve' => 'Approve purchase orders',
        'purchases.pay' => 'Record supplier payments',
        'customers.manage' => 'Manage customers and credit accounts',
        'pos.sell' => 'Use point of sale',
        'pos.discount' => 'Apply POS discounts',
        'pos.price_override' => 'Override POS sale price',
        'returns.manage' => 'Manage returns',
        'daily_closing.perform' => 'Perform Daily Closing',
        'daily_closing.approve' => 'Approve Daily Closing',
        'daily_closing.reopen' => 'Reopen a finalized Daily Closing',
        'safe.view' => 'View cash safe',
        'safe.transfer_pos' => 'Transfer closed POS cash to safe',
        'safe.manage' => 'Manage safe cash movements and safes',
        'safe.close' => 'Perform Safe Closing',
        'safe.approve' => 'Approve Safe Closing',
        'safe.reopen' => 'Reopen Safe Closing',
        'reports.view' => 'View reports',
        'accounting.manage' => 'Manage accounting',
        'settings.manage' => 'Manage pharmacy settings',
        'sync.manage' => 'Manage devices and synchronization',
    ];

    private const ROLE_PERMISSIONS = [
        'owner' => '*',
        'administrator' => '*',
        'pharmacist' => [
            'dashboard.view', 'branches.view', 'medicines.manage', 'inventory.manage',
            'inventory.status', 'customers.manage', 'pos.sell', 'pos.discount', 'returns.manage',
            'daily_closing.perform', 'safe.view', 'safe.transfer_pos', 'reports.view',
        ],
        'cashier' => ['dashboard.view', 'branches.view', 'customers.manage', 'pos.sell', 'returns.manage', 'daily_closing.perform', 'safe.view', 'safe.transfer_pos'],
        'inventory' => [
            'dashboard.view', 'branches.view', 'medicines.manage', 'inventory.manage',
            'inventory.adjust', 'inventory.status', 'purchases.manage', 'reports.view',
        ],
        'purchaser' => ['dashboard.view', 'branches.view', 'medicines.manage', 'purchases.manage', 'reports.view'],
        'accountant' => [
            'dashboard.view', 'branches.view', 'purchases.pay', 'daily_closing.perform', 'daily_closing.approve',
            'daily_closing.reopen', 'safe.view', 'safe.transfer_pos', 'safe.manage', 'safe.close',
            'safe.approve', 'safe.reopen', 'reports.view', 'accounting.manage',
        ],
    ];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly TenantQuotaGuard $tenantQuotas = new TenantQuotaGuard,
    ) {}

    public function provisionOwner(Tenant $tenant, string $name, string $email, string $password): User
    {
        return $this->tenantContext->run($tenant, function () use ($name, $email, $password): User {
            return app(HostedQuotaWritePath::class)->run(
                fn (): User => $this->provisionLegacyOwner($name, Str::lower($email), $password),
                fn (): User => $this->provisionOwnerWithQuota($name, Str::lower($email), $password),
            );
        });
    }

    private function provisionLegacyOwner(string $name, string $email, string $password): User
    {
        return DB::transaction(function () use ($name, $email, $password): User {
            $this->ensurePermissions();
            $roles = $this->ensureStandardRoles();

            $user = User::query()->firstOrCreate(
                ['email' => $email],
                [
                    'name' => $name,
                    'password' => $password,
                    'is_active' => true,
                ],
            );

            $user->roles()->sync([$roles['owner']->id]);

            return $user;
        });
    }

    private function provisionOwnerWithQuota(string $name, string $email, string $password): User
    {
        if (! $this->tenantContext->has()) {
            throw new LogicException('Owner quota changes require an initialized tenant.');
        }

        $connection = DB::connection(TenantQuotaGuard::CONNECTION);
        $save = function () use ($connection, $name, $email, $password): User {
            $model = (new User)->setConnection($connection->getName());
            $ownerRole = null;
            $owner = $this->tenantQuotas->findOrCreate(
                $connection,
                TenantQuotaResource::User,
                true,
                static fn (): ?User => $model->newQuery()->where('email', $email)->lockForUpdate()->first(),
                function () use ($model, $name, $email, $password, &$ownerRole): User {
                    $this->ensurePermissions();
                    $ownerRole = $this->ensureStandardRoles()['owner'];

                    return $model->newQuery()->create([
                        'name' => $name,
                        'email' => $email,
                        'password' => $password,
                        'is_active' => true,
                    ]);
                },
            );

            if ($ownerRole === null) {
                $this->ensurePermissions();
                $ownerRole = $this->ensureStandardRoles()['owner'];
            }

            $owner->roles()->sync([$ownerRole->id]);

            return $owner;
        };

        return match ($connection->transactionLevel()) {
            0 => $connection->transaction($save),
            1 => $save(),
            default => throw new LogicException('Owner quota changes cannot run in a nested transaction.'),
        };
    }

    public function ensureForTenant(Tenant $tenant): array
    {
        return $this->tenantContext->run($tenant, function (): array {
            return DB::transaction(function (): array {
                $this->ensurePermissions();

                return $this->ensureStandardRoles();
            });
        });
    }

    public function ensurePermissions(): void
    {
        foreach (self::PERMISSIONS as $code => $name) {
            Permission::query()->updateOrCreate(['code' => $code], ['name' => $name]);
        }
    }

    private function ensureStandardRoles(): array
    {
        $allPermissionIds = Permission::query()->pluck('id');
        $permissionsByCode = Permission::query()->pluck('id', 'code');
        $roles = [];

        foreach (self::ROLE_PERMISSIONS as $code => $permissionCodes) {
            $role = Role::query()->firstOrCreate(
                ['code' => $code],
                ['name' => Str::headline($code), 'is_system' => true],
            );

            $ids = $permissionCodes === '*'
                ? $allPermissionIds
                : collect($permissionCodes)->map(fn (string $permission) => $permissionsByCode[$permission]);

            $role->permissions()->sync($ids);
            $roles[$code] = $role;
        }

        return $roles;
    }
}
