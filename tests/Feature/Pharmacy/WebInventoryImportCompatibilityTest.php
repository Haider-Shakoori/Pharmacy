<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Branch;
use App\Models\Medicine;
use App\Models\User;
use App\Services\Access\RbacProvisioner;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Subscriptions\TrialProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebInventoryImportCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_template_respects_current_branch_location(): void
    {
        $tenant = $this->createTenant();
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        app(TrialProvisioner::class)->provision($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@example.test', 'password123');

        $other = $tenant->run(function () use ($owner, $main) {
            $branch = Branch::query()->create(['code' => 'B2', 'name' => 'Other', 'is_active' => true]);
            $location = $branch->locations()->create(['code' => 'MAIN', 'name' => 'Other stock', 'kind' => 'store', 'is_active' => true]);
            Medicine::query()->create(['medicine_code' => 'IMPORT-TEST', 'brand_name' => 'Import test', 'sale_unit' => 'tablet', 'is_active' => true]);
            $user = User::query()->findOrFail($owner->id);
            $user->forceFill(['branch_access_mode' => 'assigned'])->save();
            $user->branches()->sync([$main->branch_id]);

            return $location;
        });

        $this->onTenantDomain($tenant)->actingAs($owner)
            ->get('/inventory/import-template?stock_location_id='.$main->id)
            ->assertOk()->assertDownload('inventory-stock-template.csv');
        $this->onTenantDomain($tenant)->actingAs($owner)
            ->get('/inventory/import-template?stock_location_id='.$other->id)
            ->assertForbidden();
    }
}
