<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Branch;
use App\Models\CashSafe;
use App\Models\Customer;
use App\Models\Medicine;
use App\Models\Permission;
use App\Models\ProductBatch;
use App\Models\Role;
use App\Models\Sale;
use App\Models\StockLocation;
use App\Models\User;
use App\Services\Access\RbacProvisioner;
use App\Services\Branches\BranchScopeService;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Subscriptions\TrialProvisioner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class BranchAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_branch_permissions_are_independent_from_inventory_and_user_management(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant(['slug' => 'branch-permission-test']);
        app(TrialProvisioner::class)->provision($tenant);
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@permissions.test', 'password123');
        [$staff, $branch, $role] = app(TenantContext::class)->run($tenant, function (): array {
            $branch = Branch::query()->create(['code' => 'EMPTY', 'name' => 'Empty branch', 'is_active' => true]);
            $role = Role::query()->create(['code' => 'branch-test-custom', 'name' => 'Branch test custom', 'is_system' => false]);
            $role->permissions()->sync(Permission::query()->whereIn('code', ['inventory.manage', 'users.manage'])->pluck('id'));
            $staff = User::query()->create(['name' => 'Staff', 'email' => 'staff@permissions.test', 'password' => 'password123', 'is_active' => true]);
            $staff->roles()->attach($role->id);

            return [$staff, $branch, $role];
        });
        $this->actingAs($staff);
        $this->onTenantDomain($tenant)->get('/inventory/locations')->assertForbidden();
        $this->onTenantDomain($tenant)->postJson('/inventory/branches', ['code' => 'DENIED', 'name' => 'Denied'])->assertForbidden();
        $this->onTenantDomain($tenant)->putJson('/inventory/branches/'.$branch->id, ['code' => 'EDIT', 'name' => 'Edited'])->assertForbidden();
        $this->onTenantDomain($tenant)->postJson('/inventory/branches/'.$branch->id.'/status', ['is_active' => false])->assertForbidden();
        $this->onTenantDomain($tenant)->get('/users/create')->assertForbidden();
        app(TenantContext::class)->run($tenant, fn () => $role->permissions()->attach(Permission::query()->where('code', 'branches.view')->value('id')));
        $this->onTenantDomain($tenant)->get('/inventory/locations')->assertOk()->assertSee('Empty branch');
        $this->actingAs($owner);
        $this->onTenantDomain($tenant)->put('/inventory/branches/'.$branch->id, ['code' => 'EMPTY', 'name' => 'Renamed branch'])->assertRedirect();
        $this->onTenantDomain($tenant)->post('/inventory/branches/'.$branch->id.'/status', ['is_active' => '0'])->assertRedirect();
        $this->onTenantDomain($tenant)->postJson('/inventory/branches/'.$main->branch_id.'/status', ['is_active' => false])->assertUnprocessable();
        app(TenantContext::class)->run($tenant, function () use ($branch, $main): void {
            $this->assertFalse($branch->fresh()->is_active);
            $this->assertSame('Renamed branch', $branch->fresh()->name);
            $this->assertTrue($main->branch->is_active);
        });
    }

    public function test_restricted_account_can_only_access_assigned_branch_pos_and_inventory(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant(['slug' => 'branch-access-test']);
        app(TrialProvisioner::class)->provision($tenant);
        $first = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@branch.test', 'password123');
        [$second, $batchA, $batchB, $medicine, $role] = app(TenantContext::class)->run($tenant, function () use ($tenant, $first) {
            $branch = Branch::query()->create(['code' => 'B2', 'name' => 'Other branch', 'is_active' => true]);
            $second = StockLocation::query()->create(['branch_id' => $branch->id, 'code' => 'B2-MAIN', 'name' => 'Other store', 'is_active' => true]);
            $medicine = Medicine::query()->create(['medicine_code' => 'BA-1', 'brand_name' => 'Branch medicine']);
            $batch = fn ($location, $key) => ProductBatch::query()->create([
                'medicine_id' => $medicine->id, 'branch_id' => $location->branch_id, 'stock_location_id' => $location->id,
                'batch_key' => $key, 'batch_number' => $key, 'status' => 'active', 'received_quantity' => '10',
                'available_quantity' => '10', 'purchase_cost' => '10', 'sale_price' => '20', 'expires_at' => today()->addYear(),
            ]);
            $roles = app(RbacProvisioner::class)->ensureForTenant($tenant);

            return [$second, $batch($first, 'LOT-A'), $batch($second, 'LOT-B'), $medicine, $roles['owner']];
        });
        $this->actingAs($owner);
        $userForm = ['name' => 'Restricted', 'email' => 'restricted@branch.test', 'password' => 'password123', 'is_active' => '1', 'role_ids' => [$role->id], 'branch_access_restricted' => '1'];
        $this->onTenantDomain($tenant)->get('/users/create')->assertOk()->assertSee('name="branch_ids[]"', false);
        $this->onTenantDomain($tenant)->get('/inventory/locations')->assertOk();
        $this->onTenantDomain($tenant)->putJson('/users/'.$owner->id, [...$userForm, 'name' => $owner->name, 'email' => $owner->email, 'branch_ids' => [$first->branch_id]])->assertUnprocessable()->assertJsonValidationErrors('branch_access_restricted');
        config(['branch_access.assignment_enabled' => false]);
        $this->onTenantDomain($tenant)->postJson('/users', [...$userForm, 'branch_ids' => [$first->branch_id]])
            ->assertUnprocessable()->assertJsonValidationErrors('branch_access_restricted');
        config(['branch_access.assignment_enabled' => true]);
        $this->onTenantDomain($tenant)->postJson('/users', $userForm)->assertUnprocessable()->assertJsonValidationErrors('branch_ids');
        $this->onTenantDomain($tenant)->post('/users', [...$userForm, 'branch_ids' => [$first->branch_id]])->assertRedirect();
        $staff = app(TenantContext::class)->run($tenant, fn () => User::query()->where('email', 'restricted@branch.test')->firstOrFail());
        $this->assertTrue($staff->branch_access_restricted);
        $this->assertSame('assigned', $staff->branch_access_mode);
        app(TenantContext::class)->run($tenant, function () use ($staff, $first): void {
            $this->assertSame([$first->branch_id], $staff->branches()->pluck('branches.id')->all());
            $scope = app(BranchScopeService::class)->forUser($staff->id);
            $this->assertSame('assigned', $scope['mode']);
            $this->assertSame([$first->id], $scope['location_ids']);
        });
        $this->onTenantDomain($tenant)->get('/users')->assertOk()->assertSee($first->branch->name)->assertSee(__('branch_access.all_branches'));
        $customer = app(TenantContext::class)->run($tenant, fn () => Customer::query()->create(['name' => 'Shared customer', 'is_active' => true]));
        $payload = fn ($location, $key) => [
            'customer_id' => $customer->id,
            'stock_location_id' => $location->id, 'idempotency_key' => $key,
            'lines' => [['medicine_id' => $medicine->id, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 20]],
        ];
        $otherSale = $this->onTenantDomain($tenant)->postJson('/pos/sales', $payload($second, 'other-sale'))->assertCreated()->json('sale_id');
        $this->actingAs($staff);
        $this->onTenantDomain($tenant)->get('/pos')->assertOk()->assertViewHas('locations', fn ($locations) => $locations->pluck('id')->all() === [$first->id]);
        $this->onTenantDomain($tenant)->getJson('/pos/search?'.http_build_query(['location' => $second->id, 'q' => 'BA-1']))->assertForbidden();
        $this->onTenantDomain($tenant)->getJson('/pos/search?'.http_build_query(['location' => $first->id, 'q' => 'BA-1']))->assertOk()->assertJsonCount(1, 'data');
        $this->onTenantDomain($tenant)->postJson('/pos/sales', $payload($second, 'denied'))->assertForbidden();
        $this->onTenantDomain($tenant)->get('/pos/sales/'.$otherSale.'/receipt')->assertForbidden();
        $this->onTenantDomain($tenant)->get('/pos/sales/'.$otherSale.'/returns/create')->assertForbidden();
        $this->onTenantDomain($tenant)->get('/inventory/batches/'.$batchB->id)->assertForbidden();
        $this->onTenantDomain($tenant)->get('/inventory/batches/'.$batchA->id)->assertOk();
        $this->onTenantDomain($tenant)->get('/inventory')->assertOk()->assertViewHas('batches', fn ($batches) => $batches->pluck('id')->all() === [$batchA->id]);
        $this->onTenantDomain($tenant)->get('/inventory/import-template?stock_location_id='.$second->id)->assertForbidden();
        $this->onTenantDomain($tenant)->postJson('/inventory/adjustments', ['product_batch_id' => $batchB->id, 'quantity_delta' => 1, 'reason_code' => 'found_stock', 'reason' => 'Test'])->assertForbidden();
        $this->onTenantDomain($tenant)->postJson('/pos/held', [
            'id' => (string) Str::uuid(), 'version' => 0, 'stock_location_id' => $second->id,
            'lines' => $payload($second, 'unused')['lines'], 'estimated_total' => 20,
        ])->assertForbidden();
        $this->onTenantDomain($tenant)->get('/users')->assertForbidden();
        $this->onTenantDomain($tenant)->postJson('/pos/sales', $payload($first, 'allowed'))->assertCreated();
        $this->onTenantDomain($tenant)->get('/')->assertOk()->assertViewIs('pharmacy.branch-dashboard')->assertViewHas('salesCount', 1);
        $this->onTenantDomain($tenant)->get('/reports')->assertOk()->assertViewIs('pharmacy.reports.branch')->assertViewHas('sales', fn ($sales) => $sales->count() === 1 && $sales->first()->stock_location_id === $first->id);
        $csv = $this->onTenantDomain($tenant)->get('/reports/export?type=sales')->assertOk()->streamedContent();
        $this->assertStringNotContainsString(app(TenantContext::class)->run($tenant, fn () => Sale::query()->findOrFail($otherSale)->sale_number), $csv);
        $this->onTenantDomain($tenant)->get('/reports/export?type=purchases')->assertForbidden();
        $this->onTenantDomain($tenant)->get('/customers')->assertOk()->assertViewHas('customers', fn ($customers) => $customers->first()->sales_count === 1);
        $this->onTenantDomain($tenant)->get('/customers/'.$customer->id)->assertOk()->assertViewHas('sales', fn ($sales) => $sales->count() === 1 && $sales->first()->stock_location_id === $first->id);
        $this->onTenantDomain($tenant)->get('/customers/'.$customer->id.'/statement')->assertForbidden();
        $this->onTenantDomain($tenant)->postJson('/customers/'.$customer->id.'/payments', [
            'sale_id' => $otherSale, 'amount' => 1, 'method' => 'cash', 'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();
        foreach (['/purchase-orders', '/suppliers', '/accounting', '/settings', '/roles', '/alerts'] as $route) {
            $this->onTenantDomain($tenant)->get($route)->assertForbidden();
        }
        $this->onTenantDomain($tenant)->get('/inventory/locations')->assertOk()->assertViewHas('branches', fn ($branches) => $branches->pluck('id')->all() === [$first->branch_id]);
        $this->onTenantDomain($tenant)->get('/daily-closing?location='.$second->id)->assertForbidden();
        $this->onTenantDomain($tenant)->get('/daily-closing?location='.$first->id)->assertOk()->assertViewHas('locations', fn ($locations) => $locations->pluck('id')->all() === [$first->id]);
        $this->onTenantDomain($tenant)->postJson('/daily-closing/shifts/open', ['stock_location_id' => $second->id, 'opening_cash' => 0])->assertForbidden();
        $this->onTenantDomain($tenant)->postJson('/daily-closing/finalize', ['stock_location_id' => $second->id])->assertForbidden();
        $this->onTenantDomain($tenant)->postJson('/safe/safes', ['stock_location_id' => $second->id, 'name' => 'Other safe', 'code' => 'DENIED'])->assertForbidden();
        $safeB = app(TenantContext::class)->run($tenant, fn () => CashSafe::query()->create(['stock_location_id' => $second->id, 'name' => 'Other safe', 'code' => 'SAFE-B', 'is_active' => true]));
        $this->onTenantDomain($tenant)->get('/safe?safe='.$safeB->id)->assertForbidden();
        $this->onTenantDomain($tenant)->get('/safe')->assertOk()->assertViewHas('safes', fn ($safes) => ! $safes->contains('id', $safeB->id));
        app(TenantContext::class)->run($tenant, function () use ($staff, $batchA, $batchB): void {
            $this->assertSame(2, Sale::query()->count());
            $this->assertSame('9.0000', $batchA->fresh()->available_quantity);
            $this->assertSame('9.0000', $batchB->fresh()->available_quantity);
            $staff->branches()->detach();
        });
        $this->onTenantDomain($tenant)->getJson('/pos/search?'.http_build_query(['location' => $first->id, 'q' => 'BA-1']))->assertForbidden();
        $this->onTenantDomain($tenant)->get('/pos')->assertOk()->assertViewHas('locations', fn ($locations) => $locations->isEmpty());
    }

    public function test_shared_assignment_migrations_preserve_existing_restricted_users(): void
    {
        $tenant = $this->createTenant(['slug' => 'branch-schema-reconcile']);
        app(TrialProvisioner::class)->provision($tenant);
        $location = app(InventoryProvisioner::class)->ensureDefaults($tenant);

        app(TenantContext::class)->run($tenant, function () use ($location): void {
            $staff = User::query()->create([
                'name' => 'Restricted staff', 'email' => 'staff@schema.test',
                'password' => 'password123', 'is_active' => true, 'branch_access_restricted' => true,
            ]);
            $staff->branches()->attach($location->branch_id);
            $native = require database_path('migrations/tenant/2026_12_06_180000_create_branch_access_assignments.php');
            $web = require database_path('migrations/tenant/2026_12_07_203000_create_user_branch_access.php');
            $native->up();
            $web->up();
            $this->assertSame('assigned', $staff->fresh()->getRawOriginal('branch_access_mode'));
            $this->assertTrue($staff->fresh()->branch_access_restricted);
            $this->assertSame([$location->branch_id], $staff->branches()->pluck('branches.id')->all());

            $staff->forceFill(['branch_access_mode' => 'assigned', 'branch_access_restricted' => false])->save();
            $this->assertTrue($staff->fresh()->branch_access_restricted);
            $web->up();
            $this->assertTrue((bool) $staff->fresh()->getRawOriginal('branch_access_restricted'));
            $this->assertSame([$location->branch_id], $staff->branches()->pluck('branches.id')->all());

            // Rolling back either compatibility migration must never drop the shared assignment table.
            $web->down();
            $native->down();
            $this->assertSame([$location->branch_id], $staff->branches()->pluck('branches.id')->all());
        });
    }
}
