<?php

namespace App\Services\Purchasing;

use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Services\Accounting\LedgerPostingService;
use App\Services\DailyClosing\DailyClosingService;
use App\Services\Inventory\StockMovementService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReverseUnpaidPurchase
{
    public function __construct(
        private readonly StockMovementService $movements,
        private readonly LedgerPostingService $ledger,
        private readonly DailyClosingService $closing,
    ) {}

    /**
     * Conservative full reversal. Never guesses which receipt owns mixed or sold stock.
     * Partial returns and paid-invoice credits require a separate allocation workflow.
     */
    public function reverse(PurchaseOrder $order, string $reason, int $actorId): void
    {
        DB::transaction(function () use ($order, $reason, $actorId): void {
            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->require($order->status === 'received', 'Only fully received purchases can use full reversal.');
            $this->require(trim($reason) !== '', 'A reversal reason is required.');

            $receipts = $order->receipts()->lockForUpdate()->get();
            $this->require($receipts->isNotEmpty() && $receipts->every(fn ($receipt) => $receipt->status === 'posted' && $receipt->inventory_posted_at !== null), 'Every receipt must already be posted.');

            $invoices = $order->invoices()->lockForUpdate()->get();
            $this->require($invoices->count() === 1, 'Exactly one supplier invoice is required.');
            $invoice = $invoices->first();
            $this->require($invoice->status === 'open' && BigDecimal::of($invoice->paid_total)->isZero() && ! $invoice->payments()->exists(), 'Paid or partially paid invoices require supplier credit or refund processing.');
            $this->require(BigDecimal::of($invoice->balance_due)->isEqualTo($invoice->grand_total), 'Invoice balance is inconsistent.');

            $journal = JournalEntry::query()->where('source_type', PurchaseInvoice::class)
                ->where('source_id', $invoice->id)->where('source_event', 'recorded')
                ->where('status', 'posted')->lockForUpdate()->first();
            $this->require($journal !== null && BigDecimal::of($journal->total_debit)->isEqualTo($invoice->grand_total), 'Original accounting entry is missing or inconsistent.');

            $value = BigDecimal::zero();
            foreach ($receipts as $receipt) {
                foreach ($receipt->lines()->get() as $line) {
                    $movement = StockMovement::query()->where('idempotency_key', "grn:{$receipt->id}:{$line->id}")->first();
                    $this->require($movement !== null, 'Original receipt stock movement is missing.');
                    $batch = ProductBatch::query()->lockForUpdate()->findOrFail($movement->product_batch_id);
                    $quantity = BigDecimal::of($line->received_quantity)->plus($line->bonus_quantity);
                    $location = StockLocation::query()->lockForUpdate()->findOrFail($batch->stock_location_id);
                    $this->require(! $this->closing->salesBlocked($location, $this->closing->businessDate()), 'The current business day is closed.');
                    $this->require($batch->goods_receipt_id === $receipt->id
                        && $movement->source_type === GoodsReceipt::class && $movement->source_id === $receipt->id
                        && $movement->source_line_id === $line->id && $movement->stock_location_id === $location->id
                        && ($receipt->stock_location_id === null || $receipt->stock_location_id === $location->id), 'Batch provenance does not match the receipt.');
                    $this->require($batch->movements()->count() === 1 && BigDecimal::of($batch->available_quantity)->isEqualTo($quantity) && BigDecimal::of($batch->received_quantity)->isEqualTo($quantity) && BigDecimal::of($movement->quantity_delta)->isEqualTo($quantity), 'Mixed, sold or adjusted stock cannot use full reversal.');
                    $this->require($movement->unit_cost !== null && BigDecimal::of($batch->purchase_cost)->isEqualTo($movement->unit_cost), 'Batch valuation has changed.');
                    $value = $value->plus($quantity->multipliedBy($batch->purchase_cost));
                    $this->movements->record(
                        $batch, (string) $quantity->negated(), 'purchase_return', GoodsReceipt::class,
                        $receipt->id, "purchase-reversal:{$receipt->id}:{$line->id}", $actorId,
                        $line->id, $reason, $batch->purchase_cost,
                        ['purchase_order_id' => $order->id, 'purchase_invoice_id' => $invoice->id, 'original_movement_id' => $movement->id],
                    );
                }
            }

            $this->require($value->isEqualTo($invoice->grand_total), 'Receipt inventory valuation differs from the invoice; a financial correction is required.');
            $reversal = $this->ledger->reverse($journal, $reason, $actorId);
            $reversal->update(['business_date' => $this->closing->businessDate()]);
            $invoice->update(['status' => 'cancelled', 'balance_due' => '0.0000']);
            $order->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        }, 3);
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['purchase_return' => $message]);
        }
    }
}
