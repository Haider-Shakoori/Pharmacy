<?php

namespace App\Services\Branches;

use App\Models\CustomerSettlement;
use App\Models\GoodsReceipt;
use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\SaleReturnRefund;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Accounting\OperationalAccountingService;
use App\Services\DailyClosing\DailyClosingService;
use App\Services\Inventory\InventoryAdjustmentService;
use App\Services\Inventory\PostGoodsReceiptToInventory;
use App\Services\Mobile\MobileGoodsReceiptService;
use App\Services\Purchasing\PurchaseTotalsCalculator;
use App\Services\Sales\PosSaleService;
use App\Services\Sales\SaleReturnService;
use App\Services\Sync\SyncAccessContext;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class MobileBranchCommandService
{
    public const TYPES = [
        'mobile.branch.purchase.create',
        'mobile.branch.purchase.transition',
        'mobile.branch.receipt.capture',
        'mobile.branch.receipt.post',
        'mobile.branch.invoice.post',
        'mobile.branch.inventory.adjust',
        'mobile.branch.sale.return',
        'mobile.branch.sale.checkout',
    ];

    public function __construct(
        private readonly PurchaseTotalsCalculator $totals,
        private readonly MobileGoodsReceiptService $receipts,
        private readonly PostGoodsReceiptToInventory $poster,
        private readonly InventoryAdjustmentService $adjustments,
        private readonly SaleReturnService $returns,
        private readonly DailyClosingService $closing,
        private readonly OperationalAccountingService $accounting,
        private readonly PosSaleService $pos,
    ) {}

    public function execute(SyncAccessContext $session, array $scope, array $event): array
    {
        $key = $event['idempotency_key'];
        try {
            // This savepoint rolls back reservation, stock, journals and result
            // together even if a caller handles a rejected acknowledgement.
            return DB::connection('tenant')->transaction(function () use ($session, $scope, $event, $key): array {
                $type = $event['event_type'];
                $payload = $event['payload'];
                $identity = Validator::make($payload, [
                    'idempotency_key' => ['required', 'uuid', Rule::in([$key])],
                    'actor_id' => ['required', 'string', Rule::in([(string) $session->userId])],
                    'stock_location_id' => ['required', 'ulid', Rule::in($scope['location_ids'])],
                ])->validate();
                $location = StockLocation::query()->where('is_active', true)
                    ->whereIn('branch_id', $scope['branch_ids'])->lockForUpdate()->findOrFail($identity['stock_location_id']);
                $permission = match ($type) {
                    'mobile.branch.purchase.create', 'mobile.branch.receipt.capture', 'mobile.branch.invoice.post' => 'purchases.manage',
                    'mobile.branch.purchase.transition' => ($payload['operation'] ?? null) === 'approve' ? 'purchases.approve' : 'purchases.manage',
                    'mobile.branch.receipt.post' => 'inventory.manage',
                    'mobile.branch.inventory.adjust' => 'inventory.adjust',
                    'mobile.branch.sale.return' => 'returns.manage',
                    'mobile.branch.sale.checkout' => 'pos.sell',
                    default => null,
                };
                abort_unless($permission !== null && in_array($permission, $scope['permissions'], true), 403);
                $user = User::query()->where('is_active', true)->lockForUpdate()->findOrFail($session->userId);

                $hash = hash('sha256', json_encode($this->canonical($payload), JSON_THROW_ON_ERROR));
                $journal = DB::connection('tenant')->table('mobile_branch_command_receipts');
                $journal->insertOrIgnore([
                    'idempotency_key' => $key, 'actor_id' => $user->id, 'stock_location_id' => $location->id,
                    'event_type' => $type, 'payload_hash' => $hash, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $receipt = (clone $journal)->where('idempotency_key', $key)->lockForUpdate()->first();
                abort_unless($receipt !== null && (int) $receipt->actor_id === $user->id
                    && $receipt->stock_location_id === $location->id && $receipt->event_type === $type
                    && hash_equals($receipt->payload_hash, $hash), 409);
                if ($receipt->server_id !== null) {
                    return $this->accepted($key, $receipt->server_id);
                }

                $id = match ($type) {
                    'mobile.branch.purchase.create' => $this->createPurchase($payload, $location, $user),
                    'mobile.branch.purchase.transition' => $this->transitionPurchase($payload, $location, $user),
                    'mobile.branch.receipt.capture' => $this->capture($payload, $location, $user, $key),
                    'mobile.branch.receipt.post' => $this->postReceipt($payload, $location, $user),
                    'mobile.branch.invoice.post' => $this->postInvoice($payload, $location, $user),
                    'mobile.branch.inventory.adjust' => $this->adjust($payload, $location, $user, $key),
                    'mobile.branch.sale.return' => $this->returnSale($payload, $location, $user, $key),
                    'mobile.branch.sale.checkout' => $this->checkout($payload, $location, $user, $key),
                };
                (clone $journal)->where('idempotency_key', $key)->update(['server_id' => $id, 'updated_at' => now()]);

                return $this->accepted($key, $id);
            });
        } catch (ValidationException $exception) {
            return $this->rejected($key, 'branch_validation_failed', (string) collect($exception->errors())->flatten()->first());
        } catch (ModelNotFoundException) {
            return $this->rejected($key, 'branch_reference_denied', 'Exact branch reference is unavailable.');
        } catch (HttpExceptionInterface $exception) {
            return $this->rejected($key, $exception->getStatusCode() === 409 ? 'branch_idempotency_conflict' : 'branch_operation_denied', 'Branch operation is not authorized or the original request conflicts.');
        }
    }

    private function canonical(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data, SORT_STRING);
        }
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->canonical($value);
            }
        }

        return $data;
    }

    private function createPurchase(array $payload, StockLocation $location, User $user): string
    {
        $data = Validator::make($payload, [
            'supplier_id' => ['required', 'ulid'],
            'order_date' => ['required', 'date_format:Y-m-d'],
            'expected_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:order_date'],
            'currency' => ['required', Rule::in(['AFN'])],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:250'],
            'lines.*.medicine_id' => ['required', 'ulid', 'distinct:strict'],
            'lines.*.ordered_quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999'],
            'lines.*.unit_cost' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999'],
            'lines.*.discount_amount' => ['nullable', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999'],
            'lines.*.landed_cost_allocated' => ['nullable', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999'],
        ])->validate();
        $supplier = Supplier::query()->where('is_active', true)->findOrFail($data['supplier_id']);
        $medicines = Medicine::query()->where('is_active', true)->whereIn('id', collect($data['lines'])->pluck('medicine_id'))
            ->get()->keyBy('id');
        if ($medicines->count() !== count($data['lines'])) {
            throw ValidationException::withMessages(['lines' => 'An ordered medicine is unavailable.']);
        }
        try {
            $totals = $this->totals->calculate($data['lines']);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['lines' => $exception->getMessage()]);
        }
        $order = PurchaseOrder::query()->create([
            'supplier_id' => $supplier->id, 'stock_location_id' => $location->id,
            'number' => 'PO-'.now()->format('Ymd').'-'.Str::upper(Str::ulid()->toBase32()),
            'status' => 'draft', 'order_date' => $data['order_date'], 'expected_date' => $data['expected_date'] ?? null,
            'currency' => 'AFN', ...$totals, 'notes' => $data['notes'] ?? null, 'created_by' => $user->id,
        ]);
        foreach ($data['lines'] as $line) {
            $medicine = $medicines->get($line['medicine_id']);
            $order->lines()->create([
                'medicine_id' => $medicine->id, 'description' => trim($medicine->brand_name.' '.($medicine->strength ?? '')),
                'ordered_quantity' => $line['ordered_quantity'], 'unit_cost' => $line['unit_cost'],
                'discount_amount' => $line['discount_amount'] ?? '0', 'landed_cost_allocated' => $line['landed_cost_allocated'] ?? '0',
                'line_total' => $this->totals->lineTotal($line),
            ]);
        }

        return $order->id;
    }

    private function order(array $payload, StockLocation $location): PurchaseOrder
    {
        $data = Validator::make($payload, ['purchase_order_id' => ['required', 'ulid']])->validate();

        return PurchaseOrder::query()->where('stock_location_id', $location->id)->lockForUpdate()->findOrFail($data['purchase_order_id']);
    }

    private function transitionPurchase(array $payload, StockLocation $location, User $user): string
    {
        $data = Validator::make($payload, ['operation' => ['required', Rule::in(['submit', 'approve', 'cancel'])]])->validate();
        $order = $this->order($payload, $location);
        $changes = match ($data['operation']) {
            'submit' => $order->status === 'draft' ? ['status' => 'submitted', 'submitted_at' => now()] : null,
            'approve' => $order->status === 'submitted' ? ['status' => 'approved', 'approved_at' => now(), 'approved_by' => $user->id] : null,
            'cancel' => in_array($order->status, ['draft', 'submitted', 'approved'], true) && ! $order->receipts()->exists()
                ? ['status' => 'cancelled', 'cancelled_at' => now()] : null,
        };
        if ($changes === null) {
            throw ValidationException::withMessages(['operation' => 'Purchase order state changed.']);
        }
        $order->update($changes);

        return $order->id;
    }

    private function capture(array $payload, StockLocation $location, User $user, string $key): string
    {
        $this->order($payload, $location);
        abort_if(GoodsReceipt::query()->where('idempotency_key', $key)->exists(), 409);

        return $this->receipts->capture($user, $payload, $key)->id;
    }

    private function postReceipt(array $payload, StockLocation $location, User $user): string
    {
        $data = Validator::make($payload, ['goods_receipt_id' => ['required', 'ulid']])->validate();
        $receipt = GoodsReceipt::query()->where('stock_location_id', $location->id)
            ->whereHas('purchaseOrder', fn ($query) => $query->where('stock_location_id', $location->id))
            ->lockForUpdate()->findOrFail($data['goods_receipt_id']);

        return $this->poster->post($receipt, $location, $user->id)->id;
    }

    /** Only the existing one-order/one-receipt invoice contract is supported.
     * Partial/multi-receipt billing requires an explicit allocation policy.
     */
    private function postInvoice(array $payload, StockLocation $location, User $user): string
    {
        $data = Validator::make($payload, [
            'goods_receipt_id' => ['required', 'ulid'],
            'supplier_invoice_number' => ['required', 'string', 'max:120'],
            'invoice_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:invoice_date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'expected_total' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
        ])->validate();
        $order = $this->order($payload, $location);
        // Serialize supplier-invoice reference uniqueness among branch commands.
        $supplier = Supplier::query()->lockForUpdate()->findOrFail($order->supplier_id);
        $receipt = $order->receipts()->where('stock_location_id', $location->id)
            ->where('supplier_id', $supplier->id)->where('status', 'posted')
            ->whereNotNull('inventory_posted_at')->lockForUpdate()->findOrFail($data['goods_receipt_id']);
        if ($order->status !== 'received' || $order->currency !== 'AFN'
            || $order->receipts()->count() !== 1
            || $order->invoices()->where('status', '!=', 'cancelled')->exists()
            || ! BigDecimal::of($order->grand_total)->isEqualTo($data['expected_total'])
            || $data['invoice_date'] !== $this->closing->businessDate()
            || $this->closing->salesBlocked($location, $data['invoice_date'])) {
            throw ValidationException::withMessages(['goods_receipt_id' => 'A fully received order with one posted receipt, unchanged total and an open business day is required.']);
        }
        $lines = $order->lines()->lockForUpdate()->get();
        $received = $receipt->lines()->lockForUpdate()->get()->keyBy('purchase_order_line_id');
        if ($lines->isEmpty() || $lines->count() !== $received->count()) {
            throw ValidationException::withMessages(['goods_receipt_id' => 'Receipt lines do not match the full order.']);
        }
        foreach ($lines as $line) {
            $receivedLine = $received->get($line->id);
            if ($receivedLine === null || $receivedLine->medicine_id !== $line->medicine_id
                || ! BigDecimal::of($line->ordered_quantity)->isEqualTo($receivedLine->received_quantity)
                || ! BigDecimal::of($line->ordered_quantity)->isEqualTo($line->received_quantity)
                || ! BigDecimal::of($line->unit_cost)->isEqualTo($receivedLine->unit_cost)) {
                throw ValidationException::withMessages(['goods_receipt_id' => 'Received quantity or unit cost differs from the approved order.']);
            }
        }
        $supplierNumber = trim($data['supplier_invoice_number']);
        if ($supplierNumber === '' || PurchaseInvoice::query()->where('supplier_id', $supplier->id)
            ->where('supplier_invoice_number', $supplierNumber)->exists()) {
            throw ValidationException::withMessages(['supplier_invoice_number' => 'Supplier invoice reference is missing or already recorded.']);
        }
        $invoice = PurchaseInvoice::query()->create([
            'supplier_id' => $supplier->id, 'purchase_order_id' => $order->id, 'goods_receipt_id' => $receipt->id,
            'invoice_number' => 'PINV-'.now()->format('Ymd').'-'.Str::upper(Str::ulid()->toBase32()),
            'supplier_invoice_number' => $supplierNumber,
            'invoice_date' => $data['invoice_date'],
            'due_date' => $data['due_date'] ?? Carbon::parse($data['invoice_date'])->addDays($supplier->payment_terms_days)->toDateString(),
            'currency' => 'AFN', 'status' => 'open',
            'subtotal' => $order->subtotal, 'discount_total' => $order->discount_total,
            'landed_cost_total' => $order->landed_cost_total, 'grand_total' => $order->grand_total,
            'paid_total' => '0', 'balance_due' => $order->grand_total,
            'created_by' => $user->id, 'notes' => $data['notes'] ?? null,
        ]);
        $this->accounting->postPurchaseInvoice($invoice, $location->id);

        return $invoice->id;
    }

    private function adjust(array $payload, StockLocation $location, User $user, string $key): string
    {
        $data = Validator::make($payload, [
            'batch_id' => ['required', 'ulid'],
            'expected_quantity' => ['required', 'numeric', 'decimal:0,4', 'min:0'],
            'quantity_delta' => ['required', 'numeric', 'decimal:0,4', 'min:-999999999', 'max:999999999'],
            'reason_code' => ['required', Rule::in(['count_correction', 'damage', 'wastage', 'found_stock', 'other'])],
            'reason' => ['required', 'string', 'max:500'],
            'business_date' => ['required', 'date_format:Y-m-d'],
        ])->validate();
        $batch = ProductBatch::query()->where('stock_location_id', $location->id)->where('branch_id', $location->branch_id)
            ->lockForUpdate()->findOrFail($data['batch_id']);
        $delta = BigDecimal::of($data['quantity_delta']);
        if ($delta->isZero() || ! BigDecimal::of($batch->available_quantity)->isEqualTo($data['expected_quantity'])
            || BigDecimal::of($batch->available_quantity)->plus($delta)->isNegative()
            || ($delta->isPositive() && ($batch->isExpired() || ! in_array($batch->status, ['active', 'depleted'], true)))
            || $data['business_date'] !== $this->closing->businessDate()
            || $this->closing->salesBlocked($location, $data['business_date'])) {
            throw ValidationException::withMessages(['quantity_delta' => 'Stock or business date changed. Review before retrying.']);
        }
        abort_if(StockMovement::query()->where('idempotency_key', $key)->exists(), 409);

        return $this->adjustments->post($batch, (string) $delta, $data['reason_code'], $data['reason'], $user->id, $key)->id;
    }

    /** Online credit and non-cash checkout uses live stock, price and credit policy. */
    private function checkout(array $payload, StockLocation $location, User $user, string $key): string
    {
        $data = Validator::make($payload, [
            'customer_id' => ['nullable', 'ulid'],
            'business_date' => ['required', 'date_format:Y-m-d'],
            'expected_total' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
            'prescription_reference' => ['nullable', 'string', 'max:160'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.medicine_id' => ['required', 'ulid', 'distinct:strict'],
            'lines.*.quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
            'payments' => ['required', 'array', 'min:1', 'max:4'],
            'payments.*.method' => ['required', 'distinct:strict', Rule::in(['cash', 'bank', 'mobile', 'credit'])],
            'payments.*.amount' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
            'payments.*.reference' => ['nullable', 'string', 'max:160'],
        ])->validate();
        $total = collect($data['payments'])->reduce(fn (BigDecimal $sum, array $payment) => $sum->plus($payment['amount']), BigDecimal::zero());
        if ($data['business_date'] !== $this->closing->businessDate()
            || ! $total->isEqualTo($data['expected_total'])
            || (collect($data['payments'])->contains('method', 'credit') && empty($data['customer_id']))) {
            throw ValidationException::withMessages(['payments' => 'Review the current business date, exact payment total and selected customer.']);
        }
        abort_if(Sale::query()->where('idempotency_key', $key)->exists(), 409);
        $sale = $this->pos->checkout($user, [
            ...$data, 'stock_location_id' => $location->id, 'idempotency_key' => $key,
            '_strict_branch_scope' => true, '_allow_inactive_references' => false,
        ]);
        if (! BigDecimal::of($sale->grand_total)->isEqualTo($data['expected_total'])
            || ! BigDecimal::of($sale->change_total)->isZero()) {
            throw ValidationException::withMessages(['expected_total' => 'The server-calculated sale total changed; review before retrying.']);
        }

        return $sale->id;
    }

    private function returnSale(array $payload, StockLocation $location, User $user, string $key): string
    {
        $data = Validator::make($payload, [
            'sale_id' => ['required', 'ulid'],
            'business_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.sale_line_id' => ['required', 'ulid', 'distinct:strict'],
            'lines.*.quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
            'expected_due' => ['nullable', 'numeric', 'decimal:0,4', 'min:0'],
            'refunds' => ['required', 'array', 'min:1', 'max:4'],
            'refunds.*.method' => ['required', 'distinct:strict', Rule::in(['cash', 'bank', 'mobile', 'credit'])],
            'refunds.*.amount' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
            'refunds.*.reference' => ['nullable', 'string', 'max:160'],
        ])->validate();
        $sale = Sale::query()->where('stock_location_id', $location->id)->where('status', 'completed')
            ->lockForUpdate()->findOrFail($data['sale_id']);
        $due = BigDecimal::of($sale->due_total);
        $payments = $sale->payments()->lockForUpdate()->get();
        if ($data['business_date'] !== $this->closing->businessDate() || $sale->currency !== 'AFN'
            || (isset($data['expected_due']) && ! $due->isEqualTo($data['expected_due']))
            || (! isset($data['expected_due']) && (! $due->isZero() || $payments->contains(fn ($payment) => $payment->method !== 'cash')))) {
            throw ValidationException::withMessages(['sale_id' => 'The original outstanding balance or business date changed. Review the sale before returning it.']);
        }
        $settlements = CustomerSettlement::query()->where('sale_id', $sale->id)->lockForUpdate()->get();
        $previous = SaleReturnRefund::query()->whereIn('sale_return_id',
            SaleReturn::query()->where('sale_id', $sale->id)->where('status', 'completed')->select('id'))
            ->lockForUpdate()->get();
        $credit = BigDecimal::zero();
        $totalRefund = BigDecimal::zero();
        foreach ($data['refunds'] as $refund) {
            $amount = BigDecimal::of($refund['amount']);
            $method = $refund['method'];
            $totalRefund = $totalRefund->plus($amount);
            if ($method === 'credit') {
                if ($sale->customer_id === null || $amount->isGreaterThan($due)) {
                    throw ValidationException::withMessages(['refunds' => 'Credit refund exceeds the original outstanding receivable.']);
                }
                $credit = $credit->plus($amount);

                continue;
            }
            $received = $payments->where('method', $method)->concat($settlements->where('method', $method))
                ->reduce(fn (BigDecimal $sum, $payment) => $sum->plus($payment->amount), BigDecimal::zero());
            if ($method === 'cash') {
                $received = $received->minus($sale->change_total);
            }
            $priorRefund = $previous->where('method', $method)
                ->reduce(fn (BigDecimal $sum, $refund) => $sum->plus($refund->amount), BigDecimal::zero());
            if ($amount->isGreaterThan($received->minus($priorRefund))) {
                throw ValidationException::withMessages(['refunds' => 'Refund exceeds previously collected funds in the selected method.']);
            }
        }
        $lineIds = collect($data['lines'])->pluck('sale_line_id');
        $lines = $sale->lines()->whereIn('id', $lineIds)->lockForUpdate()->get();
        abort_unless($lines->count() === $lineIds->count(), 403);
        foreach ($lines as $line) {
            foreach ($line->allocations()->lockForUpdate()->get() as $allocation) {
                ProductBatch::query()->where('stock_location_id', $location->id)
                    ->where('branch_id', $location->branch_id)->lockForUpdate()->findOrFail($allocation->product_batch_id);
            }
        }
        $refunded = SaleReturn::query()->where('sale_id', $sale->id)->where('status', 'completed')->sum('refund_total');
        if (BigDecimal::of($refunded)->plus($totalRefund)->isGreaterThan($sale->grand_total)) {
            throw ValidationException::withMessages(['refunds' => 'Refund exceeds original sale amount.']);
        }
        abort_if(SaleReturn::query()->where('idempotency_key', $key)->exists(), 409);

        $return = $this->returns->process($sale, $user, [...$data, 'idempotency_key' => $key]);
        if ($credit->isPositive()) {
            $remaining = $due->minus($credit);
            $sale->update([
                'due_total' => (string) $remaining,
                'payment_status' => $remaining->isZero() ? 'paid' : (BigDecimal::of($sale->paid_total)->isZero() ? 'credit' : 'partial'),
            ]);
        }

        return $return->id;
    }

    private function accepted(string $key, string $id): array
    {
        return ['idempotency_key' => $key, 'status' => 'accepted', 'server_id' => $id];
    }

    private function rejected(string $key, string $code, string $message): array
    {
        return ['idempotency_key' => $key, 'status' => 'rejected', 'code' => $code, 'message' => $message,
            'retryable' => true, 'requires_reconciliation' => true];
    }
}
