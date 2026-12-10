<?php

namespace Tests\Feature\Pharmacy;

use App\Models\JournalEntry;
use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\StockMovement;
use App\Services\Access\RbacProvisioner;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Subscriptions\TrialProvisioner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OpeningStockCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_opening_stock_creates_one_batch_movement_and_balanced_journal(): void
    {
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        $location = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@opening.test', 'password123');
        $medicine = app(TenantContext::class)->run($tenant, fn () => Medicine::query()->create([
            'medicine_code' => 'OPEN-TEST', 'brand_name' => 'Opening stock fixture',
        ]));
        $payload = [
            'medicine_id' => $medicine->id, 'stock_location_id' => $location->id,
            'batch_number' => 'OPEN-LOT', 'expires_at' => today()->addYear()->toDateString(),
            'quantity' => '8', 'purchase_cost' => '5', 'sale_price' => '9',
        ];
        $this->onTenantDomain($tenant)->actingAs($owner, 'web');
        $this->post('/inventory/opening-stock', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/inventory/opening-stock', $payload)->assertRedirect()->assertSessionHasErrors('batch_number');

        app(TenantContext::class)->run($tenant, function () use ($location, $medicine): void {
            $batch = ProductBatch::query()->where('medicine_id', $medicine->id)->sole();
            $this->assertSame('8.0000', $batch->available_quantity);
            $this->assertSame($location->id, $batch->stock_location_id);
            $this->assertSame(1, StockMovement::query()->where('source_type', 'opening_stock')->where('source_id', $batch->id)->count());
            $journal = JournalEntry::query()->where('source_type', ProductBatch::class)->where('source_id', $batch->id)->sole();
            $this->assertSame(2, $journal->lines()->count());
        });
    }
}
