<?php

namespace App\Services\Mobile;

use App\Models\JournalEntry;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoice;
use App\Models\StockLocation;
use App\Models\Supplier;
use App\Services\Accounting\AccountingProvisioner;
use App\Services\Accounting\LedgerPostingService;
use App\Services\DailyClosing\DailyClosingService;
use App\Services\Inventory\StockMovementService;
use App\Services\Sync\SyncAccessContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MobileSupplierReturnService
{
    public function __construct(
        private readonly StockMovementService $movements,
        private readonly AccountingProvisioner $accounts,
        private readonly LedgerPostingService $ledger,
        private readonly DailyClosingService $closing,
    ) {}

    public function post(SyncAccessContext $context, string $key, array $payload): string
    {
        abort_unless(count(array_intersect(['inventory.adjust', 'purchases.manage', 'accounting.manage'], $context->permissions)) === 3, 403);
        $data = Validator::make($payload, [
            'idempotency_key' => ['required', 'uuid', Rule::in([$key])],
            'actor_id' => ['required', 'string', Rule::in([(string) $context->userId])],
            'invoice_id' => ['required', 'string', 'max:64'],
            'supplier_id' => ['required', 'string', 'max:64'],
            'batch_id' => ['required', 'string', 'max:64'],
            'location_id' => ['required', 'string', 'max:64'],
            'business_date' => ['required', 'date_format:Y-m-d'],
            'quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
            'expected_quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
            'expected_due' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
            'expected_credit' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
            'reason' => ['required', 'string', 'max:200'],
        ])->validate();
        ksort($data);
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return $context->tenant->run(fn () => DB::transaction(function () use ($context, $data, $key, $hash): string {
            $location = StockLocation::query()->where('is_active', true)->lockForUpdate()->findOrFail($data['location_id']);
            $invoice = PurchaseInvoice::query()->where('supplier_id', $data['supplier_id'])->lockForUpdate()->findOrFail($data['invoice_id']);
            $existing = DB::table('supplier_credit_notes')->where('id', $key)->lockForUpdate()->first();
            if ($existing) {
                abort_unless((int) $existing->actor_id === $context->userId && hash_equals($existing->payload_hash, $hash), 409);

                return $key;
            }
            if ($this->closing->businessDate() !== $data['business_date'] || $this->closing->salesBlocked($location, $data['business_date'])) {
                throw ValidationException::withMessages(['business_date' => 'Business day changed or closed; synchronize and review.']);
            }
            $batch = ProductBatch::query()->where('stock_location_id', $location->id)->where('supplier_id', $invoice->supplier_id)->lockForUpdate()->findOrFail($data['batch_id']);
            if ($invoice->currency !== 'AFN' || $invoice->status === 'cancelled' || ! $invoice->goods_receipt_id || $batch->goods_receipt_id !== $invoice->goods_receipt_id ||
                ! JournalEntry::query()->where('idempotency_key', 'accounting:purchase-invoice:'.$invoice->id)->where('status', 'posted')->exists()) {
                throw ValidationException::withMessages(['invoice_id' => 'An AFN invoice with a posted journal and the exact original goods receipt is required.']);
            }
            $quantity = BigDecimal::of($data['quantity']);
            $available = BigDecimal::of($batch->available_quantity);
            $due = BigDecimal::of($invoice->balance_due);
            $credit = $quantity->multipliedBy(BigDecimal::of($batch->purchase_cost))->toScale(4, RoundingMode::HalfUp);
            if ($batch->status === 'recalled' || ! $available->isEqualTo(BigDecimal::of($data['expected_quantity'])) || $quantity->isGreaterThan($available) ||
                ! $due->isEqualTo(BigDecimal::of($data['expected_due'])) || ! $credit->isEqualTo(BigDecimal::of($data['expected_credit'])) || ! $credit->isPositive() || $credit->isGreaterThan($due)) {
                throw ValidationException::withMessages(['quantity' => 'Stock, acquisition cost or unpaid balance changed, or return requires a cash refund. Synchronize and review.']);
            }
            DB::table('supplier_credit_notes')->insert([
                'id' => $key, 'purchase_invoice_id' => $invoice->id, 'supplier_id' => $invoice->supplier_id, 'product_batch_id' => $batch->id,
                'actor_id' => $context->userId, 'business_date' => $data['business_date'], 'quantity' => (string) $quantity, 'amount' => (string) $credit,
                'reason' => $data['reason'], 'payload_hash' => $hash, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->movements->record($batch, (string) $quantity->negated(), 'supplier_return', self::class, $key, 'supplier-credit:'.$key, $context->userId, reason: $data['reason'], unitCost: $batch->purchase_cost);
            $this->ledger->post([
                'business_date' => $data['business_date'], 'currency' => 'AFN', 'source_type' => self::class, 'source_id' => $key, 'source_event' => 'credited',
                'idempotency_key' => 'accounting:supplier-credit:'.$key, 'description' => 'Supplier credit note '.$invoice->invoice_number, 'posted_by' => $context->userId,
            ], [
                ['account' => $this->accounts->account('accounts_payable'), 'debit' => (string) $credit, 'counterparty_type' => Supplier::class, 'counterparty_id' => $invoice->supplier_id],
                ['account' => $this->accounts->account('inventory'), 'credit' => (string) $credit, 'stock_location_id' => $location->id, 'counterparty_type' => Supplier::class, 'counterparty_id' => $invoice->supplier_id],
            ]);
            $remaining = $due->minus($credit);
            $invoice->update(['balance_due' => (string) $remaining, 'status' => $remaining->isZero() ? 'paid' : 'partially_paid']);

            return $key;
        }));
    }
}
