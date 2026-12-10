<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\StorePurchaseOrderRequest;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\Medicine;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Services\Branches\WebBranchContext;
use App\Services\Purchasing\ApplySupplierCredit;
use App\Services\Purchasing\PurchaseTotalsCalculator;
use App\Services\Purchasing\RecordPurchaseReturn;
use App\Services\Purchasing\ReverseUnpaidPurchase;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PurchaseOrderController extends Controller
{
    public function index(Request $request, WebBranchContext $branch): View
    {
        $search = trim((string) $request->query('search'));
        $status = (string) $request->query('status');

        return view('pharmacy.purchasing.orders.index', [
            'orders' => PurchaseOrder::query()
                ->when($branch->scoped($request), fn ($q) => $q->whereIn('stock_location_id', $branch->locations($request)->select('id')))
                ->with('supplier:id,name')
                ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                    ->where('number', 'like', "%{$search}%")
                    ->orWhereHas('supplier', fn ($supplier) => $supplier->where('name', 'like', "%{$search}%"))))
                ->when($status !== '', fn ($query) => $query->where('status', $status))
                ->latest('order_date')
                ->paginate(config('pharmacy.performance.default_page_size'))
                ->withQueryString(),
            'search' => $search,
            'status' => $status,
        ]);
    }

    public function create(Request $request, WebBranchContext $branch): View
    {
        $copy = null;
        if ($request->filled('corrected_from')) {
            $source = PurchaseOrder::query()->with('lines')->findOrFail($request->validate(['corrected_from' => ['required', 'ulid']])['corrected_from']);
            abort_unless($source->status === 'cancelled' && $source->receipts()->whereNotNull('inventory_posted_at')->exists()
                && $source->invoices()->where('status', 'cancelled')->exists(), 422, 'Only reversed posted purchases can be copied for correction.');
            $this->assertOrder($request, $source, $branch);
            $copy = $source;
        }

        return view('pharmacy.purchasing.orders.create', [
            'copyPurchase' => $copy,
            'locations' => $branch->locations($request)->orderBy('name')->get(),
            'scoped' => $branch->scoped($request),
            'suppliers' => Supplier::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']),
            'medicines' => Medicine::query()->where('is_active', true)->orderBy('brand_name')->get(['id', 'brand_name', 'generic_name', 'strength', 'purchase_unit']),
        ]);
    }

    public function store(StorePurchaseOrderRequest $request, PurchaseTotalsCalculator $calculator, WebBranchContext $branch): RedirectResponse
    {
        $data = $request->validated();

        if ($branch->scoped($request)) {
            abort_unless(filled($data['stock_location_id'] ?? null), 403);
        }
        if (filled($data['stock_location_id'] ?? null)) {
            abort_unless($branch->locations($request)->whereKey($data['stock_location_id'])->exists(), 403);
        }

        $order = DB::transaction(function () use ($data, $calculator, $request): PurchaseOrder {
            try {
                $totals = $calculator->calculate($data['lines']);
            } catch (\InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['lines' => $exception->getMessage()]);
            }

            $order = PurchaseOrder::query()->create([
                'supplier_id' => $data['supplier_id'],
                'stock_location_id' => $data['stock_location_id'] ?? null,
                'number' => 'PO-'.now()->format('Ymd').'-'.Str::upper(Str::ulid()->toBase32()),
                'status' => 'draft',
                'order_date' => $data['order_date'],
                'expected_date' => $data['expected_date'] ?? null,
                'currency' => strtoupper($data['currency']),
                ...$totals,
                'notes' => $data['notes'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            $medicines = Medicine::query()->whereIn('id', collect($data['lines'])->pluck('medicine_id'))->get()->keyBy('id');

            foreach ($data['lines'] as $line) {
                $medicine = $medicines->get($line['medicine_id']);
                $order->lines()->create([
                    'medicine_id' => $medicine->id,
                    'description' => trim($medicine->brand_name.' '.($medicine->strength ?? '')),
                    'ordered_quantity' => $line['ordered_quantity'],
                    'unit_cost' => $line['unit_cost'],
                    'discount_amount' => $line['discount_amount'] ?? '0',
                    'landed_cost_allocated' => $line['landed_cost_allocated'] ?? '0',
                    'line_total' => $calculator->lineTotal($line),
                ]);
            }

            return $order;
        });

        return redirect()->route('pharmacy.purchase-orders.show', $order)->with('success', 'Purchase order created.');
    }

    public function edit(PurchaseOrder $purchaseOrder, Request $request, WebBranchContext $branch): View
    {
        $this->assertOrder($request, $purchaseOrder, $branch);
        abort_unless(in_array($purchaseOrder->status, ['draft', 'approved'], true) && ! $purchaseOrder->receipts()->exists() && ! $purchaseOrder->invoices()->exists(), 422, 'Only draft or approved purchases without receipts or invoices can be edited.');

        return view('pharmacy.purchasing.orders.create', [
            'order' => $purchaseOrder->load('lines'),
            'locations' => $branch->locations($request)->orderBy('name')->get(),
            'scoped' => $branch->scoped($request),
            'suppliers' => Supplier::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']),
            'medicines' => Medicine::query()->where('is_active', true)->orderBy('brand_name')->get(['id', 'brand_name', 'generic_name', 'strength', 'purchase_unit']),
        ]);
    }

    public function update(StorePurchaseOrderRequest $request, PurchaseOrder $purchaseOrder, PurchaseTotalsCalculator $calculator, WebBranchContext $branch): RedirectResponse
    {
        $data = $request->validated();

        $this->assertOrder($request, $purchaseOrder, $branch);
        abort_if(isset($data['stock_location_id']) && $data['stock_location_id'] !== $purchaseOrder->stock_location_id, 422, 'Purchase location cannot be changed.');

        DB::transaction(function () use ($data, $purchaseOrder, $calculator): void {
            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($purchaseOrder->id);
            abort_unless(in_array($order->status, ['draft', 'approved'], true) && ! $order->receipts()->exists() && ! $order->invoices()->exists(), 422, 'Only draft or approved purchases without receipts or invoices can be edited.');

            try {
                $totals = $calculator->calculate($data['lines']);
            } catch (\InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['lines' => $exception->getMessage()]);
            }

            $order->update([
                'status' => 'draft',
                'submitted_at' => null,
                'approved_at' => null,
                'approved_by' => null,
                'supplier_id' => $data['supplier_id'],
                'order_date' => $data['order_date'],
                'expected_date' => $data['expected_date'] ?? null,
                'currency' => strtoupper($data['currency']),
                'notes' => $data['notes'] ?? null,
                ...$totals,
            ]);

            $medicines = Medicine::query()->whereIn('id', collect($data['lines'])->pluck('medicine_id'))->get()->keyBy('id');
            $order->lines()->delete();

            foreach ($data['lines'] as $line) {
                $medicine = $medicines->get($line['medicine_id']);
                $order->lines()->create([
                    'medicine_id' => $medicine->id,
                    'description' => trim($medicine->brand_name.' '.($medicine->strength ?? '')),
                    'ordered_quantity' => $line['ordered_quantity'],
                    'unit_cost' => $line['unit_cost'],
                    'discount_amount' => $line['discount_amount'] ?? '0',
                    'landed_cost_allocated' => $line['landed_cost_allocated'] ?? '0',
                    'line_total' => $calculator->lineTotal($line),
                ]);
            }
        });

        return redirect()->route('pharmacy.purchase-orders.show', $purchaseOrder)->with('success', 'Purchase order updated.');
    }

    public function show(PurchaseOrder $purchaseOrder, Request $request, WebBranchContext $branch): View
    {
        $this->assertOrder($request, $purchaseOrder, $branch);
        $scoped = $branch->scoped($request);
        $purchaseOrder->load(['supplier', 'lines.medicine', 'receipts.lines.medicine', 'invoices.payments' => fn ($q) => $q->when($scoped, fn ($q) => $q->where('stock_location_id', $purchaseOrder->stock_location_id))]);

        $returnHistory = StockMovement::query()->where('source_type', GoodsReceipt::class)
            ->whereIn('source_id', $purchaseOrder->receipts->pluck('id'))
            ->where('movement_type', 'purchase_return')->with('medicine:id,brand_name')->latest('occurred_at')->get();
        $credits = app(ApplySupplierCredit::class);
        $availableCredits = $returnHistory->filter(fn ($movement) => ($movement->metadata['settlement_method'] ?? null) === 'credit')
            ->map(fn ($movement) => ['movement' => $movement, 'remaining' => (string) $credits->remaining($movement)])
            ->filter(fn ($item) => BigDecimal::of($item['remaining'])->isPositive());

        return view('pharmacy.purchasing.orders.show', [
            'order' => $purchaseOrder,
            'returnHistory' => $returnHistory,
            'availableCredits' => $availableCredits,
            'scoped' => $scoped,
            'creditTargets' => $availableCredits->isEmpty() ? collect() : PurchaseInvoice::query()
                ->when($scoped, fn ($q) => $q->whereHas('purchaseOrder', fn ($o) => $o->where('stock_location_id', $purchaseOrder->stock_location_id))->whereHas('goodsReceipt', fn ($r) => $r->where('stock_location_id', $purchaseOrder->stock_location_id)))
                ->where('supplier_id', $purchaseOrder->supplier_id)->where('currency', 'AFN')
                ->whereIn('status', ['open', 'partially_paid'])->where('balance_due', '>', 0)
                ->where('purchase_order_id', '!=', $purchaseOrder->id)->orderBy('invoice_date')->get(['id', 'invoice_number', 'balance_due']),
            'stockLocations' => StockLocation::query()->when($scoped, fn ($q) => $q->whereKey($purchaseOrder->stock_location_id))
                ->with('branch')
                ->where('is_active', true)
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function submit(PurchaseOrder $purchaseOrder, Request $request, WebBranchContext $branch): RedirectResponse
    {
        $this->assertOrder($request, $purchaseOrder, $branch);
        abort_unless($purchaseOrder->status === 'draft', 422, 'Only draft purchase orders can be submitted.');

        $purchaseOrder->update(['status' => 'submitted', 'submitted_at' => now()]);

        return back()->with('success', 'Purchase order submitted for approval.');
    }

    public function approve(Request $request, PurchaseOrder $purchaseOrder, WebBranchContext $branch): RedirectResponse
    {
        $this->assertOrder($request, $purchaseOrder, $branch);
        abort_unless($request->user()->hasPermission('purchases.approve'), 403);
        abort_unless($purchaseOrder->status === 'submitted', 422, 'Only submitted purchase orders can be approved.');

        $purchaseOrder->update([
            'status' => 'approved',
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);

        return back()->with('success', 'Purchase order approved.');
    }

    private function assertOrder(Request $request, PurchaseOrder $order, WebBranchContext $branch): void
    {
        if ($branch->scoped($request)) {
            abort_unless($order->stock_location_id, 403);
            $branch->assertLocation($request, $order->stock_location_id);
            abort_if($order->receipts()->where(fn ($q) => $q->whereNull('stock_location_id')->orWhere('stock_location_id', '!=', $order->stock_location_id))->exists(), 403);
        }
    }

    private function assertInvoiceScope(PurchaseOrder $order): void
    {
        abort_if($order->invoices()->whereDoesntHave('goodsReceipt', fn ($q) => $q->where('stock_location_id', $order->stock_location_id))->exists(), 403);
    }

    public function returnLine(Request $request, PurchaseOrder $purchaseOrder, RecordPurchaseReturn $returns, WebBranchContext $branch): RedirectResponse
    {
        $this->assertOrder($request, $purchaseOrder, $branch);
        abort_unless($request->user()->hasPermission('purchases.manage')
            && $request->user()->hasPermission('inventory.adjust')
            && $request->user()->hasPermission('accounting.manage')
            && $request->user()->hasPermission('purchases.pay'), 403);
        $data = $request->validate([
            'receipt_line_id' => ['required', 'ulid'],
            'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4', 'max:999999999'],
            'reason' => ['required', 'string', 'max:160'],
            'settlement_method' => ['required', 'in:bank,cash,credit'],
            'landed_cost_treatment' => ['nullable', 'in:refundable,non_refundable'],
            'refund_reference' => ['nullable', 'string', 'max:120'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        if ($branch->scoped($request)) {
            abort_unless(GoodsReceiptLine::query()->whereKey($data['receipt_line_id'])->whereHas('receipt', fn ($q) => $q->where('purchase_order_id', $purchaseOrder->id)->where('stock_location_id', $purchaseOrder->stock_location_id))->exists(), 403);
            $this->assertInvoiceScope($purchaseOrder);
        }
        $returns->record($purchaseOrder, $data, $request->user()->id);

        return back()->with('success', 'Supplier return recorded.');
    }

    public function applySupplierCredit(Request $request, PurchaseOrder $purchaseOrder, ApplySupplierCredit $credits, WebBranchContext $branch): RedirectResponse
    {
        $this->assertOrder($request, $purchaseOrder, $branch);
        abort_unless($request->user()->hasPermission('purchases.manage')
            && $request->user()->hasPermission('purchases.pay')
            && $request->user()->hasPermission('accounting.manage'), 403);

        $data = $request->validate([
            'credit_id' => ['required', 'ulid'],
            'invoice_id' => ['required', 'ulid'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,4', 'max:999999999'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        if ($branch->scoped($request)) {
            $this->assertInvoiceScope($purchaseOrder);
            abort_unless(StockMovement::query()->whereKey($data['credit_id'])->where('stock_location_id', $purchaseOrder->stock_location_id)->where('source_type', GoodsReceipt::class)->whereIn('source_id', $purchaseOrder->receipts()->select('id'))->exists(), 403);
            abort_unless(PurchaseInvoice::query()->whereKey($data['invoice_id'])->whereHas('purchaseOrder', fn ($q) => $q->where('stock_location_id', $purchaseOrder->stock_location_id))->whereHas('goodsReceipt', fn ($q) => $q->where('stock_location_id', $purchaseOrder->stock_location_id))->exists(), 403);
        }
        $credits->apply($purchaseOrder, $data, $request->user()->id);

        return back()->with('success', 'Supplier credit applied.');
    }

    public function reverseUnpaid(Request $request, PurchaseOrder $purchaseOrder, ReverseUnpaidPurchase $reversal, WebBranchContext $branch): RedirectResponse
    {
        $this->assertOrder($request, $purchaseOrder, $branch);
        abort_unless($request->user()->hasPermission('purchases.manage')
            && $request->user()->hasPermission('inventory.adjust')
            && $request->user()->hasPermission('accounting.manage'), 403);

        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        if ($branch->scoped($request)) {
            $this->assertInvoiceScope($purchaseOrder);
        }
        $reversal->reverse($purchaseOrder, $data['reason'], $request->user()->id);

        return back()->with('success', 'Purchase reversed and supplier liability cancelled.');
    }

    public function cancel(PurchaseOrder $purchaseOrder, Request $request, WebBranchContext $branch): RedirectResponse
    {
        $this->assertOrder($request, $purchaseOrder, $branch);
        abort_if($purchaseOrder->receipts()->exists(), 422, 'A purchase order with goods receipts cannot be cancelled.');
        abort_if(in_array($purchaseOrder->status, ['cancelled', 'closed'], true), 422);

        $purchaseOrder->update(['status' => 'cancelled', 'cancelled_at' => now()]);

        return back()->with('success', 'Purchase order cancelled.');
    }
}
