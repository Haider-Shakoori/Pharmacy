<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\Sale;
use App\Services\Access\RbacProvisioner;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Subscriptions\TrialProvisioner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class HeldPosInvoiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_hold_resume_and_checkout_are_persistent_and_do_not_duplicate_sales(): void
    {
        $tenant = $this->createTenant(['slug' => 'held-pos']);
        app(TrialProvisioner::class)->provision($tenant);
        $location = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'held@pos.test', 'password123');
        $medicineId = app(TenantContext::class)->run($tenant, function () use ($location) {
            $medicine = Medicine::query()->create(['medicine_code' => 'HOLD-1', 'brand_name' => 'Held medicine']);
            ProductBatch::query()->create([
                'medicine_id' => $medicine->id, 'branch_id' => $location->branch_id,
                'stock_location_id' => $location->id, 'batch_key' => 'HOLD-LOT',
                'status' => 'active', 'received_quantity' => '10', 'available_quantity' => '10',
                'purchase_cost' => '10', 'sale_price' => '20', 'expires_at' => today()->addYear(),
            ]);

            return $medicine->id;
        });
        $this->actingAs($owner);
        $id = (string) Str::uuid();
        $draft = [
            'id' => $id, 'version' => 0, 'stock_location_id' => $location->id,
            'lines' => [['medicine_id' => $medicineId, 'quantity' => '2']],
            'estimated_total' => 40,
        ];
        $this->onTenantDomain($tenant)->postJson('/pos/held', $draft)->assertOk()->assertJsonPath('version', 1);
        $this->onTenantDomain($tenant)->postJson('/pos/held', $draft)->assertOk()->assertJsonPath('version', 1);
        $this->onTenantDomain($tenant)->getJson('/pos/held')->assertOk()->assertJsonCount(1, 'data');
        app(TenantContext::class)->run($tenant, function (): void {
            $this->assertSame(0, Sale::query()->count());
            $this->assertSame('10.0000', ProductBatch::query()->firstOrFail()->available_quantity);
        });
        $this->onTenantDomain($tenant)->getJson('/pos/held/'.$id)->assertOk()->assertJsonPath('cart.0.id', $medicineId);
        $checkout = [
            'held_version' => 1, 'idempotency_key' => 'held:'.$id,
            'stock_location_id' => $location->id, 'lines' => $draft['lines'],
            'payments' => [['method' => 'cash', 'amount' => '40']],
        ];
        $saleId = $this->onTenantDomain($tenant)->postJson('/pos/held/'.$id.'/checkout', $checkout)->assertCreated()->json('sale_id');
        $this->onTenantDomain($tenant)->postJson('/pos/held/'.$id.'/checkout', $checkout)->assertCreated()->assertJsonPath('sale_id', $saleId);
        $this->onTenantDomain($tenant)->getJson('/pos/held')->assertOk()->assertJsonCount(0, 'data');
        app(TenantContext::class)->run($tenant, function () use ($saleId): void {
            $this->assertSame(1, Sale::query()->count());
            $this->assertSame('8.0000', ProductBatch::query()->firstOrFail()->available_quantity);
            $this->assertSame($saleId, DB::table('held_pos_invoices')->value('completed_sale_id'));
        });
    }
}
