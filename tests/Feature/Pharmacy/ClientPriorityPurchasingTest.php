<?php

namespace Tests\Feature\Pharmacy;

use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Accounting\OperationalAccountingService;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Inventory\PostGoodsReceiptToInventory;
use App\Services\Purchasing\RecordPurchaseReturn;
use App\Services\Purchasing\ReverseUnpaidPurchase;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClientPriorityPurchasingTest extends TestCase
{
    use RefreshDatabase;

    public function test_partial_unpaid_return_updates_stock_and_supplier_balance_exactly_once(): void
    {
        $tenant = $this->createTenant(['slug' => 'supplier-return-test']);
        $location = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        app(TenantContext::class)->run($tenant, function () use ($location): void {
            [$order, $receipt, $invoice, $user] = $this->purchase($location);
            $data = [
                'receipt_line_id' => $receipt->lines()->firstOrFail()->id,
                'quantity' => '2',
                'reason' => 'Supplier accepted return',
                'settlement_method' => 'credit',
                'idempotency_key' => (string) Str::uuid(),
            ];
            $service = app(RecordPurchaseReturn::class);
            $service->record($order, $data, $user->id);
            $service->record($order, $data, $user->id);
            $this->assertSame('8.0000', ProductBatch::query()->firstOrFail()->available_quantity);
            $this->assertSame('80.0000', $invoice->fresh()->balance_due);
            $this->assertSame('80.0000', $invoice->fresh()->grand_total);
            $this->assertSame(1, StockMovement::query()->where('movement_type', 'purchase_return')->count());
            $this->assertSame(2, JournalEntry::query()->count());
        });
    }

    public function test_unsold_unpaid_purchase_can_be_reversed_without_deleting_history(): void
    {
        $tenant = $this->createTenant(['slug' => 'supplier-reversal-test']);
        $location = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        app(TenantContext::class)->run($tenant, function () use ($location): void {
            [$order, $receipt, $invoice, $user] = $this->purchase($location);
            app(ReverseUnpaidPurchase::class)->reverse($order, 'Correction required', $user->id);
            $this->assertSame('0.0000', ProductBatch::query()->firstOrFail()->available_quantity);
            $this->assertSame('cancelled', $order->fresh()->status);
            $this->assertSame('cancelled', $invoice->fresh()->status);
            $this->assertSame('0.0000', $invoice->fresh()->balance_due);
            $this->assertSame('posted', $receipt->fresh()->status);
            $this->assertSame(2, StockMovement::query()->count());
            $this->assertSame(2, JournalEntry::query()->count());
        });
    }

    private function purchase($location): array
    {
        $user = User::query()->create(['name' => 'Owner', 'email' => 'purchasing@example.test', 'password' => 'password123']);
        $supplier = Supplier::query()->create(['code' => 'SUP-TEST', 'name' => 'Supplier']);
        $medicine = Medicine::query()->create(['medicine_code' => 'MED-TEST', 'brand_name' => 'Medicine']);
        $order = PurchaseOrder::query()->create([
            'supplier_id' => $supplier->id, 'number' => 'PO-TEST', 'status' => 'approved',
            'order_date' => today(), 'currency' => 'AFN', 'subtotal' => '100',
            'discount_total' => '0', 'landed_cost_total' => '0', 'grand_total' => '100',
            'created_by' => $user->id,
        ]);
        $line = $order->lines()->create([
            'medicine_id' => $medicine->id, 'description' => 'Medicine',
            'ordered_quantity' => '10', 'received_quantity' => '0', 'unit_cost' => '10',
            'discount_amount' => '0', 'landed_cost_allocated' => '0', 'line_total' => '100',
        ]);
        $receipt = GoodsReceipt::query()->create([
            'purchase_order_id' => $order->id, 'supplier_id' => $supplier->id,
            'receipt_number' => 'GRN-TEST', 'status' => 'pending_inventory',
            'received_at' => now(), 'created_by' => $user->id,
        ]);
        $receipt->lines()->create([
            'purchase_order_line_id' => $line->id, 'medicine_id' => $medicine->id,
            'received_quantity' => '10', 'bonus_quantity' => '0',
            'expires_at' => today()->addYear(), 'unit_cost' => '10', 'sale_price' => '15',
        ]);
        app(PostGoodsReceiptToInventory::class)->post($receipt, $location, $user->id);
        $invoice = PurchaseInvoice::query()->create([
            'supplier_id' => $supplier->id, 'purchase_order_id' => $order->id,
            'goods_receipt_id' => $receipt->id, 'invoice_number' => 'PINV-TEST',
            'invoice_date' => today(), 'currency' => 'AFN', 'status' => 'open',
            'subtotal' => '100', 'discount_total' => '0', 'landed_cost_total' => '0',
            'grand_total' => '100', 'paid_total' => '0', 'balance_due' => '100',
            'created_by' => $user->id,
        ]);
        app(OperationalAccountingService::class)->postPurchaseInvoice($invoice);

        return [$order, $receipt, $invoice, $user];
    }
}
