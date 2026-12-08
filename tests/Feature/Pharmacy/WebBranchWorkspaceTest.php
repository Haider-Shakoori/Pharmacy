<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Branch;
use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\Sale;
use App\Models\User;
use App\Services\Access\RbacProvisioner;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Subscriptions\TrialProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WebBranchWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_draft_is_non_effective_and_web_scope_denies_cross_branch_requests(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@example.test', 'password123');
        [$cashier, $second, $firstBatch, $secondBatch, $medicine] = $tenant->run(function () use ($tenant, $main): array {
            $roles = app(RbacProvisioner::class)->ensureForTenant($tenant);
            $cashier = User::query()->create(['name' => 'Cashier', 'email' => 'cashier@example.test', 'password' => 'password123', 'is_active' => true]);
            $cashier->roles()->sync([$roles['cashier']->id, $roles['pharmacist']->id]);
            $branch = Branch::query()->create(['code' => 'B2', 'name' => 'Other branch', 'is_active' => true]);
            $second = $branch->locations()->create(['code' => 'MAIN', 'name' => 'Other stock', 'kind' => 'store', 'is_active' => true]);
            $medicine = Medicine::query()->create(['medicine_code' => 'M1', 'brand_name' => 'Sample medicine', 'sale_unit' => 'tablet']);
            $make = fn ($loc, $lot) => ProductBatch::query()->create(['medicine_id' => $medicine->id, 'branch_id' => $loc->branch_id, 'stock_location_id' => $loc->id, 'batch_number' => $lot, 'batch_key' => $lot, 'status' => 'active', 'received_quantity' => 10, 'available_quantity' => 10, 'purchase_cost' => 3, 'sale_price' => 5]);

            return [$cashier, $second, $make($main, 'LOT-A'), $make($second, 'LOT-B'), $medicine];
        });
        $this->onTenantDomain($tenant)->actingAs($owner)->get('/users/'.$cashier->id.'/edit')->assertOk()->assertSee('Branch assignment draft');
        $this->post('/users/'.$cashier->id.'/branch-draft', ['mode' => 'assigned', 'branch_ids' => [$main->branch_id]])->assertRedirect();
        $tenant->run(function () use ($cashier, $main): void {
            $this->assertSame('all', $cashier->fresh()->branch_access_mode);
            $this->assertSame(0, $cashier->branches()->count());
            $this->assertSame([$main->branch_id], json_decode(DB::table('branch_assignment_drafts')->where('user_id', $cashier->id)->value('branch_ids'), true));
        });
        $this->post('/branches/select', ['branch_id' => $main->branch_id])->assertRedirect();
        $this->get('/inventory')->assertOk()->assertSee('LOT-A')->assertDontSee('LOT-B');
        $this->getJson('/pos/search?q=Sample&location='.$second->id)->assertForbidden();
        $this->post('/branches/select', ['branch_id' => ''])->assertRedirect();
        $this->get('/inventory')->assertOk()->assertSee('LOT-B');
        // Simulate the eventual authorized rollout in a disposable test database.
        $tenant->run(function () use ($cashier, $main): void {
            $cashier->forceFill(['branch_access_mode' => 'assigned'])->save();
            $cashier->branches()->sync([$main->branch_id]);
        });
        $this->actingAs($cashier)->get('/')->assertOk()->assertViewIs('pharmacy.branch-dashboard')->assertDontSee('Other branch');
        $this->get('/branches/workspace')->assertOk()->assertDontSee('Other branch');
        $this->postJson('/branches/select', ['branch_id' => $second->branch_id])->assertForbidden();
        $this->get('/pos')->assertOk()->assertDontSee('Other stock');
        $this->get('/inventory')->assertOk()->assertSee('LOT-A')->assertDontSee('LOT-B');
        $this->getJson('/inventory/batches/'.$secondBatch->id)->assertForbidden();
        $this->get('/inventory/batches/'.$firstBatch->id)->assertOk();
        $this->getJson('/pos/search?q=Sample&location='.$second->id)->assertForbidden();
        $this->getJson('/pos/search?q=Sample&location='.$main->id)->assertOk()->assertJsonPath('data.0.available', '10.0000');
        $payload = ['stock_location_id' => $second->id, 'idempotency_key' => 'branch-web-test', 'lines' => [['medicine_id' => $medicine->id, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 5]]];
        $this->postJson('/pos/sales', $payload)->assertForbidden();
        $this->get('/reports')->assertOk()->assertViewIs('pharmacy.reports.branch')->assertDontSee('Other branch');
        $this->getJson('/reports/export?type=purchases')->assertForbidden();
        $this->get('/customers')->assertOk()->assertViewHas('customers');
        $this->getJson('/customers/create')->assertForbidden();
        $this->getJson('/users')->assertForbidden();
        $tenant->run(function (): void {
            $this->assertSame(0, Sale::query()->count());
        });
        $payload['stock_location_id'] = $main->id;
        $sale = $this->postJson('/pos/sales', $payload)->assertCreated()->json('sale_id');
        $this->get('/pos/sales/'.$sale.'/receipt')->assertOk();
        $tenant->run(function () use ($cashier, $second): void {
            $cashier->branches()->sync([$second->branch_id]);
        });
        $this->getJson('/pos/sales/'.$sale.'/receipt')->assertForbidden();
        $this->get('/inventory')->assertOk()->assertSee('LOT-B')->assertDontSee('LOT-A');
        $this->getJson('/pos/search?q=Sample&location='.$main->id)->assertForbidden();
    }
}
