<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Services\Accounting\OperationalAccountingService;
use App\Services\Branches\WebBranchContext;
use App\Services\Inventory\StockMovementService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SupplierReturnController extends Controller
{
    public function store(Request $request, Supplier $supplier, StockMovementService $movements, OperationalAccountingService $accounting, WebBranchContext $branch): RedirectResponse
    {
        $data = $request->validate([
            'product_batch_id' => ['required', 'ulid'],
            'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'purchase_invoice_id' => ['nullable', 'ulid'],
            'return_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($data, $supplier, $request, $movements, $accounting, $branch): void {
            $batch = ProductBatch::query()->lockForUpdate()->findOrFail($data['product_batch_id']);
            $branch->assertLocation($request, (string) $batch->stock_location_id);
            if ((string) $batch->supplier_id !== (string) $supplier->id) {
                throw ValidationException::withMessages(['product_batch_id' => 'The selected batch does not belong to this supplier.']);
            }

            if (! empty($data['purchase_invoice_id'])) {
                $invoice = PurchaseInvoice::query()->with('goodsReceipt')->lockForUpdate()->findOrFail($data['purchase_invoice_id']);
                if (! $invoice->goodsReceipt) {
                    throw ValidationException::withMessages(['purchase_invoice_id' => 'The selected invoice has no stock receipt.']);
                }
                $branch->assertLocation($request, (string) $invoice->goodsReceipt->stock_location_id);
                if ((string) $invoice->supplier_id !== (string) $supplier->id
                    || (string) $invoice->goodsReceipt->id !== (string) $batch->goods_receipt_id
                    || (string) $invoice->goodsReceipt->stock_location_id !== (string) $batch->stock_location_id
                    || $invoice->status === 'cancelled') {
                    throw ValidationException::withMessages(['purchase_invoice_id' => 'The invoice must match the supplier, receipt and stock location.']);
                }
            }

            $qty = BigDecimal::of((string) $data['quantity']);
            if ($qty->isGreaterThan(BigDecimal::of((string) $batch->available_quantity))) {
                throw ValidationException::withMessages(['quantity' => 'Return quantity cannot exceed the available batch quantity.']);
            }
            $cost = BigDecimal::of((string) $batch->purchase_cost);
            $total = $qty->multipliedBy($cost)->toScale(4, RoundingMode::HalfUp);
            $return = SupplierReturn::query()->create([
                'supplier_id' => $supplier->id,
                'purchase_invoice_id' => $data['purchase_invoice_id'] ?? null,
                'stock_location_id' => $batch->stock_location_id,
                'return_number' => 'SRET-'.now()->format('ymd').'-'.Str::upper(Str::random(12)),
                'return_date' => $data['return_date'],
                'status' => 'posted',
                'reason' => $data['reason'],
                'notes' => $data['notes'] ?? null,
                'total_cost' => (string) $total,
                'created_by' => $request->user()->id,
            ]);
            $line = $return->lines()->create([
                'product_batch_id' => $batch->id,
                'medicine_id' => $batch->medicine_id,
                'quantity' => (string) $qty->toScale(4),
                'unit_cost' => (string) $cost->toScale(4),
                'total_cost' => (string) $total,
                'reason' => $data['reason'],
            ]);
            $movements->record($batch, (string) $qty->negated()->toScale(4), 'supplier_return', SupplierReturn::class, $return->id, 'supplier-return:'.$return->id.':'.$batch->id, $request->user()->id, $line->id, $data['reason'], (string) $cost->toScale(4), ['supplier_id' => $supplier->id, 'purchase_invoice_id' => $data['purchase_invoice_id'] ?? null]);
            $accounting->postSupplierReturn($return->load('lines.batch'));
        });

        return back()->with('success', 'Supplier return posted and supplier balance updated.');
    }
}
