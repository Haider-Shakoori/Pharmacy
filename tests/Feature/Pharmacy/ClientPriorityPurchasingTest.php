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
use App\Services\Access\RbacProvisioner;
use App\Services\Accounting\OperationalAccountingService;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Inventory\PostGoodsReceiptToInventory;
use App\Services\Inventory\StockMovementService;
use App\Services\Purchasing\RecordPurchaseReturn;
use App\Services\Purchasing\ReverseUnpaidPurchase;
use App\Services\Subscriptions\TrialProvisioner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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

    public function test_landed_cost_returns_require_confirmation_and_balance_refundable_and_retained_charges(): void
    {
        $tenant = $this->createTenant(['slug' => 'landed-return-test']);
        $location = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        app(TenantContext::class)->run($tenant, function () use ($location): void {
            [$order, $receipt, $invoice, $user] = $this->purchase($location, 20);
            $data = [
                'receipt_line_id' => $receipt->lines()->firstOrFail()->id,
                'quantity' => '2', 'reason' => 'Supplier accepted return',
                'settlement_method' => 'credit', 'idempotency_key' => (string) Str::uuid(),
            ];
            $service = app(RecordPurchaseReturn::class);
            try {
                $service->record($order, $data, $user->id);
                $this->fail('Landed charges must be confirmed.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('purchase_return', $e->errors());
            }
            $this->assertSame('10.0000', ProductBatch::query()->firstOrFail()->available_quantity);
            $service->record($order, [...$data, 'landed_cost_treatment' => 'refundable'], $user->id);
            $this->assertSame('96.0000', $invoice->fresh()->grand_total);
            $this->assertSame('16.0000', $invoice->fresh()->landed_cost_total);
            $data['idempotency_key'] = (string) Str::uuid();
            $service->record($order, [...$data, 'landed_cost_treatment' => 'non_refundable'], $user->id);
            $service->record($order, [...$data, 'landed_cost_treatment' => 'non_refundable'], $user->id);
            $this->assertSame('76.0000', $invoice->fresh()->grand_total);
            $this->assertSame('76.0000', $invoice->fresh()->balance_due);
            $this->assertSame('16.0000', $invoice->fresh()->landed_cost_total);
            $this->assertSame('6.0000', ProductBatch::query()->firstOrFail()->available_quantity);
            $this->assertSame(2, StockMovement::query()->where('movement_type', 'purchase_return')->count());
            $this->assertSame(3, JournalEntry::query()->count());
            foreach (JournalEntry::query()->get() as $entry) {
                $this->assertSame($entry->total_debit, $entry->total_credit);
            }
        });
    }

    public function test_historical_equal_cost_mixed_batch_returns_only_provable_quantity(): void
    {
        $tenant = $this->createTenant(['slug' => 'mixed-return-test']);
        $location = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        app(TenantContext::class)->run($tenant, function () use ($location): void {
            [$order, $receipt, $invoice, $user] = $this->purchase($location);
            $originalLine = $receipt->lines()->firstOrFail();
            $batch = ProductBatch::query()->firstOrFail();
            $otherOrder = $order->replicate();
            $otherOrder->number = 'PO-OTHER';
            $otherOrder->save();
            $otherOrderLine = $order->lines()->firstOrFail()->replicate();
            $otherOrderLine->purchase_order_id = $otherOrder->id;
            $otherOrderLine->save();
            $otherReceipt = $receipt->fresh()->replicate();
            $otherReceipt->purchase_order_id = $otherOrder->id;
            $otherReceipt->receipt_number = 'GRN-OTHER';
            $otherReceipt->save();
            $otherLine = $originalLine->replicate();
            $otherLine->goods_receipt_id = $otherReceipt->id;
            $otherLine->purchase_order_line_id = $otherOrderLine->id;
            $otherLine->save();
            $batch->update(['received_quantity' => '20']);
            app(StockMovementService::class)->record($batch, '10', 'purchase_receipt', GoodsReceipt::class, $otherReceipt->id, "grn:{$otherReceipt->id}:{$otherLine->id}", $user->id, $otherLine->id, 'Historical merged receipt', '10');
            app(StockMovementService::class)->record($batch, '-6', 'sale', 'historical-sale', 'test-sale', 'historical-sale-test', $user->id, null, null, '10');
            $data = [
                'receipt_line_id' => $originalLine->id, 'quantity' => '5', 'reason' => 'Historical return',
                'settlement_method' => 'credit', 'idempotency_key' => (string) Str::uuid(),
            ];
            $service = app(RecordPurchaseReturn::class);
            try {
                $service->record($order, $data, $user->id);
                $this->fail('Quantity above proven lower bound must be rejected.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('purchase_return', $e->errors());
            }
            $this->assertSame('14.0000', $batch->fresh()->available_quantity);
            $service->record($order, [...$data, 'quantity' => '4'], $user->id);
            $this->assertSame('10.0000', $batch->fresh()->available_quantity);
            $this->assertSame('60.0000', $invoice->fresh()->balance_due);
            $this->assertSame(1, StockMovement::query()->where('movement_type', 'purchase_return')->count());
        });
    }

    public function test_received_purchase_correction_creates_one_editable_draft_and_preserves_original_history(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant(['slug' => 'po-correction-test']);
        app(TrialProvisioner::class)->provision($tenant);
        $location = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@correction.test', 'password123');
        [$order, $receipt, $invoice] = app(TenantContext::class)->run($tenant, fn () => $this->purchase($location));
        $this->actingAs($owner);
        $this->onTenantDomain($tenant)->get('/purchase-orders/'.$order->id)->assertOk()
            ->assertSee(__('purchase_returns.correct_purchase'))->assertSee(__('purchase_returns.purchase_return'));
        $this->onTenantDomain($tenant)->get('/purchase-orders/'.$order->id.'/edit')->assertStatus(422);
        $payload = ['reason' => 'Correct purchase quantities', 'correct_purchase' => '1'];
        $this->onTenantDomain($tenant)->post('/purchase-orders/'.$order->id.'/reverse-unpaid', $payload)->assertRedirect();
        $replacement = app(TenantContext::class)->run($tenant, function () use ($order, $receipt, $invoice): PurchaseOrder {
            $this->assertSame('cancelled', $order->fresh()->status);
            $this->assertSame('cancelled', $invoice->fresh()->status);
            $this->assertSame('posted', $receipt->fresh()->status);
            $this->assertSame('0.0000', ProductBatch::query()->firstOrFail()->available_quantity);
            $replacement = PurchaseOrder::query()->where('status', 'draft')->sole();
            $this->assertSame('Correction of '.$order->number, $replacement->notes);
            $this->assertSame('100.0000', $replacement->grand_total);
            $this->assertSame('10.0000', $replacement->lines()->firstOrFail()->ordered_quantity);
            $this->assertSame('0.0000', $replacement->lines()->firstOrFail()->received_quantity);
            $this->assertSame(0, $replacement->receipts()->count());
            $this->assertSame(0, $replacement->invoices()->count());
            $this->assertSame(2, JournalEntry::query()->count());

            return $replacement;
        });
        $this->onTenantDomain($tenant)->get('/purchase-orders/'.$replacement->id.'/edit')->assertOk();
        $this->onTenantDomain($tenant)->postJson('/purchase-orders/'.$order->id.'/reverse-unpaid', $payload)->assertUnprocessable();
        app(TenantContext::class)->run($tenant, function (): void {
            $this->assertSame(2, PurchaseOrder::query()->count());
            $this->assertSame(2, StockMovement::query()->count());
            $this->assertSame(2, JournalEntry::query()->count());
        });
    }

    public function test_received_purchase_correction_with_sold_stock_leaves_all_records_unchanged(): void
    {
        $tenant = $this->createTenant(['slug' => 'po-correction-blocked-test']);
        app(TrialProvisioner::class)->provision($tenant);
        $location = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@blocked.test', 'password123');
        [$order, $receipt, $invoice] = app(TenantContext::class)->run($tenant, function () use ($location): array {
            $records = $this->purchase($location);
            app(StockMovementService::class)->record(ProductBatch::query()->firstOrFail(), '-1', 'sale', 'test-sale', 'test-sale', 'correction-blocked-sale', $records[3]->id, null, null, '10');

            return $records;
        });
        $this->actingAs($owner);
        $this->onTenantDomain($tenant)->postJson('/purchase-orders/'.$order->id.'/reverse-unpaid', ['reason' => 'Incorrect purchase', 'correct_purchase' => '1'])->assertUnprocessable();
        app(TenantContext::class)->run($tenant, function () use ($order, $invoice): void {
            $this->assertSame('received', $order->fresh()->status);
            $this->assertSame('open', $invoice->fresh()->status);
            $this->assertSame('9.0000', ProductBatch::query()->firstOrFail()->available_quantity);
            $this->assertSame(1, PurchaseOrder::query()->count());
            $this->assertSame(1, JournalEntry::query()->count());
        });
    }

    private function purchase($location, int $landed = 0): array
    {
        $user = User::query()->create(['name' => 'Owner', 'email' => 'purchasing@example.test', 'password' => 'password123']);
        $supplier = Supplier::query()->create(['code' => 'SUP-TEST', 'name' => 'Supplier']);
        $medicine = Medicine::query()->create(['medicine_code' => 'MED-TEST', 'brand_name' => 'Medicine']);
        $order = PurchaseOrder::query()->create([
            'supplier_id' => $supplier->id, 'number' => 'PO-TEST', 'status' => 'approved',
            'order_date' => today(), 'currency' => 'AFN', 'subtotal' => '100',
            'discount_total' => '0', 'landed_cost_total' => (string) $landed, 'grand_total' => (string) (100 + $landed),
            'created_by' => $user->id,
        ]);
        $line = $order->lines()->create([
            'medicine_id' => $medicine->id, 'description' => 'Medicine',
            'ordered_quantity' => '10', 'received_quantity' => '0', 'unit_cost' => '10',
            'discount_amount' => '0', 'landed_cost_allocated' => (string) $landed, 'line_total' => (string) (100 + $landed),
        ]);
        $receipt = GoodsReceipt::query()->create([
            'purchase_order_id' => $order->id, 'supplier_id' => $supplier->id,
            'receipt_number' => 'GRN-TEST', 'status' => 'pending_inventory',
            'received_at' => now(), 'created_by' => $user->id,
        ]);
        $receipt->lines()->create([
            'purchase_order_line_id' => $line->id, 'medicine_id' => $medicine->id,
            'received_quantity' => '10', 'bonus_quantity' => '0',
            'batch_number' => 'TEST-LOT', 'expires_at' => today()->addYear(), 'unit_cost' => '10', 'sale_price' => '15',
        ]);
        app(PostGoodsReceiptToInventory::class)->post($receipt, $location, $user->id);
        $invoice = PurchaseInvoice::query()->create([
            'supplier_id' => $supplier->id, 'purchase_order_id' => $order->id,
            'goods_receipt_id' => $receipt->id, 'invoice_number' => 'PINV-TEST',
            'invoice_date' => today(), 'currency' => 'AFN', 'status' => 'open',
            'subtotal' => '100', 'discount_total' => '0', 'landed_cost_total' => (string) $landed,
            'grand_total' => (string) (100 + $landed), 'paid_total' => '0', 'balance_due' => (string) (100 + $landed),
            'created_by' => $user->id,
        ]);
        app(OperationalAccountingService::class)->postPurchaseInvoice($invoice);

        return [$order, $receipt, $invoice, $user];
    }
}
