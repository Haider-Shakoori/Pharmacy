<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Models\StockMovement;
use App\Models\JournalEntry;
use App\Services\Access\RbacProvisioner;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Subscriptions\TrialProvisioner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierReturnCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_supplier_return_preserves_stock_and_balanced_journal(): void
    {
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        $location = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@return.test', 'password123');
        [$supplier, $batch] = app(TenantContext::class)->run($tenant, function () use ($location): array {
            $supplier = Supplier::query()->create(['name' => 'Example supplier', 'code' => 'RET-SUP', 'is_active' => true]);
            $medicine = Medicine::query()->create(['medicine_code' => 'RET-MED', 'brand_name' => 'Example medicine']);
            $batch = ProductBatch::query()->create([
                'medicine_id' => $medicine->id, 'supplier_id' => $supplier->id,
                'branch_id' => $location->branch_id, 'stock_location_id' => $location->id,
                'batch_key' => 'RETURN-LOT', 'batch_number' => 'RETURN-LOT', 'status' => 'active',
                'received_quantity' => '10', 'available_quantity' => '10', 'purchase_cost' => '5',
                'sale_price' => '10', 'expires_at' => today()->addYear(),
            ]);

            return [$supplier, $batch];
        });

        $this->onTenantDomain($tenant)->actingAs($owner, 'web');
        $payload = [
            'product_batch_id' => $batch->id, 'quantity' => 2,
            'return_date' => today()->toDateString(), 'reason' => 'Supplier credit',
        ];
        $this->post('/suppliers/'.$supplier->id.'/returns', [...$payload, 'quantity' => 11])
            ->assertRedirect()->assertSessionHasErrors('quantity');
        $this->post('/suppliers/'.$supplier->id.'/returns', $payload)
            ->assertRedirect()->assertSessionHasNoErrors();

        app(TenantContext::class)->run($tenant, function () use ($batch, $location): void {
            $return = SupplierReturn::query()->sole();
            $this->assertSame('8.0000', $batch->fresh()->available_quantity);
            $this->assertSame('10.0000', $return->total_cost);
            $this->assertSame($location->id, $return->stock_location_id);
            $this->assertSame(1, $return->lines()->count());
            $this->assertSame(1, StockMovement::query()->where('source_type', SupplierReturn::class)->where('source_id', $return->id)->count());
            $journal = JournalEntry::query()->where('source_type', SupplierReturn::class)->where('source_id', $return->id)->sole();
            $this->assertSame(2, $journal->lines()->count());
        });
    }
}
