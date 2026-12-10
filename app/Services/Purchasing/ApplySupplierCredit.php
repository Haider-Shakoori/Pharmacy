<?php

namespace App\Services\Purchasing;

use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Services\Accounting\AccountingProvisioner;
use App\Services\Accounting\LedgerPostingService;
use App\Services\DailyClosing\DailyClosingService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApplySupplierCredit
{
    public function __construct(
        private readonly AccountingProvisioner $accounts,
        private readonly LedgerPostingService $ledger,
        private readonly DailyClosingService $closing,
    ) {}

    public function remaining(StockMovement $credit): BigDecimal
    {
        $issued = BigDecimal::of((string) ($credit->metadata['supplier_credit'] ?? '0'));
        $used = BigDecimal::of((string) JournalEntry::query()
            ->where('source_type', PurchaseInvoice::class)
            ->where('source_event', 'like', 'credit-apply:%')
            ->where('reference', $credit->id)
            ->whereIn('status', ['posted', 'reversed'])
            ->sum('total_debit'));

        return $issued->minus($used);
    }

    public function apply(PurchaseOrder $source, array $data, int $actor): void
    {
        DB::transaction(function () use ($source, $data, $actor): void {
            $source = PurchaseOrder::query()->findOrFail($source->id);
            // Serialize applications from the same supplier, then the specific credit and invoice.
            Supplier::query()->lockForUpdate()->findOrFail($source->supplier_id);
            $credit = StockMovement::query()->lockForUpdate()->findOrFail($data['credit_id']);
            $this->check($credit->movement_type === 'purchase_return'
                && $credit->source_type === GoodsReceipt::class
                && ($credit->metadata['purchase_order_id'] ?? null) === $source->id
                && ($credit->metadata['settlement_method'] ?? null) === 'credit'
                && $source->receipts()->whereKey($credit->source_id)->exists(), 'The selected return is not an eligible supplier credit.');

            $invoice = PurchaseInvoice::query()->lockForUpdate()->findOrFail($data['invoice_id']);
            $this->check($invoice->supplier_id === $source->supplier_id && $invoice->currency === 'AFN'
                && $invoice->id !== ($credit->metadata['purchase_invoice_id'] ?? null), 'Select another AFN invoice belonging to the same supplier.');

            $amount = BigDecimal::of((string) $data['amount'])->toScale(4);
            $key = 'accounting:supplier-credit:'.$data['idempotency_key'];
            $existing = JournalEntry::query()->where('idempotency_key', $key)->first();
            if ($existing) {
                $this->check($existing->source_type === PurchaseInvoice::class && $existing->source_id === $invoice->id
                    && $existing->reference === $credit->id && (int) $existing->posted_by === $actor
                    && BigDecimal::of($existing->total_debit)->isEqualTo($amount), 'Credit request conflicts with a previous application.');

                return;
            }

            $this->check($credit->idempotency_key !== null && JournalEntry::query()
                ->where('idempotency_key', 'accounting:'.$credit->idempotency_key)
                ->where('source_type', PurchaseInvoice::class)
                ->where('source_id', $credit->metadata['purchase_invoice_id'] ?? '')
                ->where('status', 'posted')->exists(), 'The original supplier credit journal is missing.');
            $due = BigDecimal::of($invoice->balance_due);
            $paid = BigDecimal::of($invoice->paid_total);
            $this->check(in_array($invoice->status, ['open', 'partially_paid'], true)
                && BigDecimal::of($invoice->grand_total)->minus($paid)->isEqualTo($due), 'Invoice balance requires reconciliation.');
            $this->check($amount->isPositive() && ! $amount->isGreaterThan($due)
                && ! $amount->isGreaterThan($this->remaining($credit)), 'Amount exceeds the invoice balance or available supplier credit.');

            // The return already debited accounts payable. Allocation only transfers
            // that existing debit between the supplier credit and the target invoice.
            $payable = $this->accounts->account('accounts_payable');
            $party = ['counterparty_type' => Supplier::class, 'counterparty_id' => $source->supplier_id];
            $targetLocation = $invoice->goodsReceipt?->stock_location_id;
            $creditLocation = $credit->stock_location_id;
            $this->ledger->post([
                'business_date' => $this->closing->businessDate(), 'currency' => 'AFN',
                'source_type' => PurchaseInvoice::class, 'source_id' => $invoice->id,
                'source_event' => 'credit-apply:'.$data['idempotency_key'],
                'source_number' => $invoice->invoice_number, 'idempotency_key' => $key,
                'reference' => $credit->id, 'description' => 'Supplier credit applied to invoice',
                'posted_by' => $actor,
            ], [
                ['account' => $payable, 'debit' => (string) $amount, 'memo' => 'Settle target invoice with supplier credit', 'stock_location_id' => $targetLocation, ...$party],
                ['account' => $payable, 'credit' => (string) $amount, 'memo' => 'Consume previously recorded supplier credit', 'stock_location_id' => $creditLocation, ...$party],
            ]);

            $netDue = $due->minus($amount);
            $invoice->update([
                'paid_total' => (string) $paid->plus($amount),
                'balance_due' => (string) $netDue,
                'status' => $netDue->isZero() ? 'paid' : 'partially_paid',
            ]);
        }, 3);
    }

    private function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['supplier_credit' => $message]);
        }
    }
}
