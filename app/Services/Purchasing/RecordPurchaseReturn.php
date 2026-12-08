<?php

namespace App\Services\Purchasing;

use App\Models\CashierShift;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Services\Accounting\AccountingProvisioner;
use App\Services\Accounting\LedgerPostingService;
use App\Services\DailyClosing\DailyClosingService;
use App\Services\Inventory\StockMovementService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordPurchaseReturn
{
    public function __construct(
        private readonly StockMovementService $movements,
        private readonly LedgerPostingService $ledger,
        private readonly AccountingProvisioner $accounts,
        private readonly DailyClosingService $closing,
    ) {}

    /**
     * Return remaining stock from an exclusively sourced lot.
     * Paid excess is either a confirmed refund or documented unapplied supplier credit.
     */
    public function record(PurchaseOrder $order, array $data, int $actor): void
    {
        $this->execute($order, $data, $actor, false);
    }

    /** Read-only calculation using the exact posting validations and allocation. */
    public function preview(PurchaseOrder $order, array $data, int $actor): array
    {
        return $this->execute($order, $data, $actor, true);
    }

    private function execute(PurchaseOrder $order, array $data, int $actor, bool $preview): ?array
    {
        return DB::transaction(function () use ($order, $data, $actor, $preview): ?array {
            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($order->id);
            $key = $preview ? null : 'supplier-return:'.$data['idempotency_key'];
            $method = $data['settlement_method'] ?? 'bank';
            $landedTreatment = $data['landed_cost_treatment'] ?? null;
            $this->check($landedTreatment === null || in_array($landedTreatment, ['refundable', 'non_refundable'], true), 'Invalid landed cost treatment.');
            $this->check(in_array($method, ['bank', 'cash', 'credit'], true), 'Unsupported supplier settlement method.');
            $existing = $preview ? null : StockMovement::query()->where('idempotency_key', $key)->first();
            if ($existing) {
                $this->check(($existing->metadata['purchase_order_id'] ?? null) === $order->id
                    && $existing->source_line_id === $data['receipt_line_id']
                    && BigDecimal::of($existing->quantity_delta)->negated()->isEqualTo((string) $data['quantity'])
                    && (int) $existing->actor_id === $actor
                    && $existing->reason === $data['reason']
                    && ($existing->metadata['refund_reference'] ?? null) === ($data['refund_reference'] ?? null)
                    && ($existing->metadata['settlement_method'] ?? 'bank') === $method
                    && ($existing->metadata['landed_cost_treatment'] ?? null) === $landedTreatment
                    && (! isset($data['native_request_hash']) || ($existing->metadata['native_request_hash'] ?? null) === $data['native_request_hash']), 'Return request conflicts with a previous operation.');

                return null;
            }
            $this->check($order->status === 'received', 'Only fully received purchases can use this return workflow.');
            $invoices = $order->invoices()->lockForUpdate()->get();
            $this->check($invoices->count() === 1, 'Exactly one supplier invoice is required.');
            $invoice = $invoices->first();
            $this->check(in_array($invoice->status, ['open', 'partially_paid', 'paid'], true) && $invoice->currency === 'AFN', 'An active AFN supplier invoice is required.');
            $this->check(BigDecimal::of($order->landed_cost_total)->isZero() || $landedTreatment !== null, 'Confirm whether the allocated landed charges are refundable.');

            $line = GoodsReceiptLine::query()->with(['receipt', 'orderLine'])->findOrFail($data['receipt_line_id']);
            $receipt = $line->receipt;
            $this->check($receipt->purchase_order_id === $order->id && $receipt->status === 'posted' && $receipt->inventory_posted_at !== null, 'Receipt does not belong to this posted purchase.');
            $this->check(BigDecimal::of($line->unit_cost)->isEqualTo($line->orderLine->unit_cost), 'Receipt price differences require a separate cost allocation review.');
            $original = StockMovement::query()->where('idempotency_key', "grn:{$receipt->id}:{$line->id}")->firstOrFail();
            $batch = ProductBatch::query()->lockForUpdate()->findOrFail($original->product_batch_id);
            $location = StockLocation::query()->lockForUpdate()->findOrFail($batch->stock_location_id);
            $date = $this->closing->businessDate();
            $this->check(! $this->closing->salesBlocked($location, $date), 'Current business day is closed.');
            $this->check($original->source_type === GoodsReceipt::class
                && $original->source_id === $receipt->id && $original->source_line_id === $line->id
                && $original->stock_location_id === $batch->stock_location_id
                && ($receipt->stock_location_id === null || $batch->stock_location_id === $receipt->stock_location_id)
                && $original->unit_cost !== null && BigDecimal::of($batch->purchase_cost)->isEqualTo($original->unit_cost)
                && BigDecimal::of($original->quantity_delta)->isEqualTo(BigDecimal::of($line->received_quantity)->plus($line->bonus_quantity)), 'Original receipt provenance or valuation does not match.');
            $quantity = BigDecimal::of((string) $data['quantity'])->toScale(4);
            $returned = BigDecimal::of((string) $batch->movements()->where('movement_type', 'purchase_return')->where('source_line_id', $line->id)->sum('quantity_delta'))->negated();
            $guaranteed = $this->guaranteedRemaining($batch, $original);
            $this->check($quantity->isPositive() && ! $quantity->isGreaterThan($batch->available_quantity)
                && ! $quantity->isGreaterThan($guaranteed)
                && ! $returned->plus($quantity)->isGreaterThan(BigDecimal::of($line->received_quantity)->plus($line->bonus_quantity)), 'Quantity exceeds provable remaining receipt stock; reconcile mixed lots first.');
            $allocation = PurchaseReturnCostAllocation::calculate(
                $line->received_quantity, $line->bonus_quantity, $line->orderLine->ordered_quantity,
                $line->unit_cost, $line->orderLine->discount_amount, $line->orderLine->landed_cost_allocated,
                (string) $returned, (string) $quantity,
            );
            $inventoryValue = BigDecimal::of($allocation['total']);
            $landed = BigDecimal::of($allocation['landed']);
            $this->check($landed->isZero() || $landedTreatment !== null, 'Confirm whether the allocated landed charges are refundable.');
            $retainedLanded = $landedTreatment === 'non_refundable' ? $landed : BigDecimal::zero()->toScale(4);
            $refundableLanded = $landed->minus($retainedLanded);
            $amount = $inventoryValue->minus($retainedLanded);
            $this->check(! $amount->isNegative(), 'Non-refundable charges exceed the return valuation.');
            $this->check($inventoryValue->isEqualTo($quantity->multipliedBy($batch->purchase_cost)->toScale(4, RoundingMode::HalfUp)),
                'Allocated return value differs from recorded stock valuation; accounting review required.');
            $subtotal = BigDecimal::of($invoice->subtotal)->minus($allocation['subtotal']);
            $discount = BigDecimal::of($invoice->discount_total)->minus($allocation['discount']);
            $invoiceLanded = BigDecimal::of($invoice->landed_cost_total)->minus($refundableLanded);
            $this->check(! $subtotal->isNegative() && ! $discount->isNegative() && ! $invoiceLanded->isNegative(), 'Return exceeds remaining invoice components.');
            $total = BigDecimal::of($invoice->grand_total);
            $paid = BigDecimal::of($invoice->paid_total);
            $due = BigDecimal::of($invoice->balance_due);
            $this->check($total->minus($paid)->isEqualTo($due) && ! $due->isNegative()
                && $total->isEqualTo(BigDecimal::of($invoice->subtotal)->minus($invoice->discount_total)->plus($invoice->landed_cost_total)) && ! $amount->isGreaterThan($total), 'Invoice balance requires reconciliation.');

            $settlement = PurchaseReturnSettlement::calculate((string) $total, (string) $paid, (string) $amount);
            $refund = BigDecimal::of($settlement['excess']);
            if ($preview) {
                return [
                    'expected_quantity' => (string) BigDecimal::of($batch->available_quantity)->toScale(4),
                    'expected_total' => (string) $total->toScale(4),
                    'expected_paid' => (string) $paid->toScale(4),
                    'expected_due' => (string) $due->toScale(4),
                    'expected_credit' => (string) $amount->toScale(4),
                    'expected_inventory_value' => (string) $inventoryValue->toScale(4),
                    'confirmed_refund' => (string) $refund->toScale(4),
                    'retained_landed' => (string) $retainedLanded->toScale(4),
                    'revised_total' => $settlement['total'],
                    'revised_paid' => $settlement['paid'],
                    'revised_due' => $settlement['due'],
                    'business_date' => $date,
                ];
            }
            $this->check($refund->isZero() || filled($data['refund_reference'] ?? null), 'Enter the confirmed refund or supplier credit note reference.');
            if ($refund->isPositive() && $method === 'cash') {
                $shift = CashierShift::query()->where('stock_location_id', $location->id)->where('user_id', $actor)
                    ->whereDate('business_date', $date)->where('status', 'open')->lockForUpdate()->first();
                $this->check($shift !== null, 'An open cashier shift is required to receive a cash refund.');
            }
            $this->check(! $refund->isGreaterThan($paid), 'Refund exceeds recorded payments.');
            if (isset($data['native_request_hash'])) {
                foreach ([
                    'expected_quantity' => $batch->available_quantity,
                    'expected_total' => $total,
                    'expected_paid' => $paid,
                    'expected_due' => $due,
                    'expected_credit' => $amount,
                    'expected_inventory_value' => $inventoryValue,
                    'confirmed_refund' => $refund,
                ] as $field => $actual) {
                    $this->check(isset($data[$field]) && BigDecimal::of($data[$field])->isEqualTo($actual),
                        'Native return calculation changed; synchronize and review.');
                }
            }

            $this->movements->record($batch, (string) $quantity->negated(), 'purchase_return', GoodsReceipt::class,
                $receipt->id, $key, $actor, $line->id, $data['reason'], $batch->purchase_cost, [
                    'purchase_order_id' => $order->id, 'purchase_invoice_id' => $invoice->id,
                    'original_movement_id' => $original->id, 'credit_amount' => (string) $amount,
                    'settlement_method' => $method,
                    'bank_refund' => $method === 'bank' ? (string) $refund : '0.0000',
                    'cash_refund' => $method === 'cash' ? (string) $refund : '0.0000',
                    'supplier_credit' => $method === 'credit' ? (string) $refund : '0.0000',
                    'refund_reference' => $data['refund_reference'] ?? null,
                    'invoice_total_before' => (string) $total, 'invoice_paid_before' => (string) $paid,
                    'cost_allocation' => $allocation,
                    'landed_cost_treatment' => $landedTreatment,
                    'refundable_landed_cost' => (string) $refundableLanded,
                    'non_refundable_landed_cost' => (string) $retainedLanded,
                    'inventory_value_removed' => (string) $inventoryValue,
                    'native_request_hash' => $data['native_request_hash'] ?? null,
                ]);

            if (! $inventoryValue->isZero()) {
                $payable = $this->accounts->account('accounts_payable');
                $party = ['counterparty_type' => Supplier::class, 'counterparty_id' => $invoice->supplier_id];
                $lines = [
                    ['account' => $this->accounts->account('inventory'), 'credit' => (string) $inventoryValue, 'stock_location_id' => $location->id, ...$party],
                ];
                if ($amount->isPositive()) {
                    $lines[] = ['account' => $payable, 'debit' => (string) $amount, ...$party];
                }
                if ($retainedLanded->isPositive()) {
                    $lines[] = ['account' => $this->accounts->account('inventory_adjustment'), 'debit' => (string) $retainedLanded, 'stock_location_id' => $location->id, ...$party];
                }
                if (! $refund->isZero() && $method !== 'credit') {
                    $lines[] = ['account' => $this->accounts->account($method === 'cash' ? 'cash_on_hand' : 'bank'), 'debit' => (string) $refund, 'stock_location_id' => $location->id, ...$party];
                    $lines[] = ['account' => $payable, 'credit' => (string) $refund, ...$party];
                }
                $this->ledger->post([
                    'business_date' => $date, 'currency' => $invoice->currency,
                    'source_type' => PurchaseInvoice::class, 'source_id' => $invoice->id,
                    'source_event' => 'return:'.$data['idempotency_key'],
                    'source_number' => $invoice->invoice_number,
                    'idempotency_key' => 'accounting:'.$key,
                    'description' => 'Supplier return: '.$data['reason'],
                    'reference' => $data['refund_reference'] ?? null, 'posted_by' => $actor,
                ], $lines);
            }

            $netTotal = BigDecimal::of($settlement['total']);
            $netPaid = BigDecimal::of($settlement['paid']);
            $netDue = BigDecimal::of($settlement['due']);
            $invoice->update([
                'subtotal' => (string) $subtotal, 'discount_total' => (string) $discount, 'landed_cost_total' => (string) $invoiceLanded, 'grand_total' => (string) $netTotal,
                'paid_total' => (string) $netPaid, 'balance_due' => (string) $netDue,
                'status' => $netDue->isZero() ? 'paid' : ($netPaid->isZero() ? 'open' : 'partially_paid'),
            ]);

            return null;
        }, 3);
    }

    /**
     * For merged historical lots, attribute every outflow to the selected
     * receipt as a conservative lower bound. Never assume a FIFO allocation
     * that was not recorded. Only identical, reconciled receipt costs qualify.
     */
    private function guaranteedRemaining(ProductBatch $batch, StockMovement $original): BigDecimal
    {
        $movements = $batch->movements()->get();
        $receipts = $movements->where('movement_type', 'purchase_receipt');
        $incoming = BigDecimal::zero();
        $outgoing = BigDecimal::zero();
        foreach ($movements as $movement) {
            $delta = BigDecimal::of($movement->quantity_delta);
            $this->check($movement->stock_location_id === $batch->stock_location_id && $movement->medicine_id === $batch->medicine_id,
                'Movement identity requires reconciliation.');
            if ($movement->movement_type === 'purchase_receipt') {
                $this->check($delta->isPositive() && $movement->unit_cost !== null
                    && BigDecimal::of($movement->unit_cost)->isEqualTo($batch->purchase_cost)
                    && $movement->source_type === GoodsReceipt::class, 'Mixed receipt costs require reconciliation.');
                if ($receipts->count() > 1) {
                    $source = GoodsReceiptLine::query()->with('receipt')->find($movement->source_line_id);
                    $this->check($source !== null && $source->receipt?->id === $movement->source_id
                        && $source->receipt->status === 'posted' && $source->receipt->inventory_posted_at !== null
                        && $source->receipt->stock_location_id === $batch->stock_location_id
                        && $source->medicine_id === $batch->medicine_id
                        && filled($batch->batch_number) && filled($source->batch_number)
                        && mb_strtolower(trim($source->batch_number)) === mb_strtolower(trim($batch->batch_number))
                        && $source->expires_at?->toDateString() === $batch->expires_at?->toDateString()
                        && $delta->isEqualTo(BigDecimal::of($source->received_quantity)->plus($source->bonus_quantity)),
                        'Historical receipt identity requires reconciliation.');
                }
                $incoming = $incoming->plus($delta);
            } else {
                $this->check(in_array($movement->movement_type, ['sale', 'purchase_return'], true) && $delta->isNegative(),
                    'Adjusted or restocked historical lots require reconciliation.');
                $outgoing = $outgoing->plus($delta->abs());
            }
        }
        $this->check($incoming->isEqualTo($batch->received_quantity) && $incoming->minus($outgoing)->isEqualTo($batch->available_quantity),
            'Historical batch movement totals require reconciliation.');

        return BigDecimal::of($original->quantity_delta)->minus($outgoing);
    }

    private function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['purchase_return' => $message]);
        }
    }
}
