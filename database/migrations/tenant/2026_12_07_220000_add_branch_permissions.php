<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $permissions = [
                'branches.view' => 'View branches and stock locations',
                'branches.create' => 'Create branches within subscription limits',
                'branches.edit' => 'Edit branch details',
                'branches.deactivate' => 'Activate or deactivate empty branches',
                'branches.assign_users' => 'Assign users to selected branches',
                'branches.manage_locations' => 'Create branch stock locations',
                'branches.assign_all' => 'Grant all-branch access to users',
            ];
            foreach ($permissions as $code => $name) {
                DB::table('permissions')->insertOrIgnore(['code' => $code, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            }
            $ids = DB::table('permissions')->whereIn('code', array_keys($permissions))->pluck('id', 'code');
            foreach (DB::table('roles')->where('is_system', true)->get(['id', 'code']) as $role) {
                $grants = match ($role->code) {
                    'owner', 'administrator' => $ids->values()->all(),
                    'pharmacist', 'cashier', 'inventory', 'purchaser', 'accountant' => [$ids['branches.view']],
                    default => [],
                };
                foreach ($grants as $id) {
                    DB::table('permission_role')->insertOrIgnore(['permission_id' => $id, 'role_id' => $role->id]);
                }
            }
        });
    }

    public function down(): void
    {
        // Retain explicitly assigned permissions and their history on rollback.
    }
};
