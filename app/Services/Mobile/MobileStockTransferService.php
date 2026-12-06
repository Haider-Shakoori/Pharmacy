<?php

namespace App\Services\Mobile;

use App\Models\ProductBatch;
use App\Models\StockLocation;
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

final class MobileStockTransferService
{
    public function __construct(
        private readonly StockMovementService $movements,
        private readonly AccountingProvisioner $accounts,
        private readonly LedgerPostingService $ledger,
        private readonly DailyClosingService $closing,
    ) {}

    public function transfer(SyncAccessContext $context, string $key, array $payload): string
    {
        abort_unless(in_array('inventory.manage', $context->permissions, true) && in_array('inventory.adjust', $context->permissions, true), 403);
        $data = Validator::make($payload, [
            'idempotency_key' => ['required', 'uuid', Rule::in([$key])],
            'actor_id' => ['required', 'string', Rule::in([(string) $context->userId])],
            'batch_id' => ['required', 'string', 'max:64'],
            'source_location_id' => ['required', 'string', 'max:64', 'different:destination_location_id'],
            'destination_location_id' => ['required', 'string', 'max:64'],
            'business_date' => ['required', 'date_format:Y-m-d'],
            'quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
            'expected_quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
            'reason' => ['required', 'string', 'max:200'],
        ])->validate();
        ksort($data);
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return $context->tenant->run(fn () => DB::transaction(function () use ($context, $key, $data, $hash): string {
            DB::table('mobile_stock_transfer_receipts')->insertOrIgnore([
                'idempotency_key' => $key, 'actor_id' => $context->userId, 'payload_hash' => $hash, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $receipt = DB::table('mobile_stock_transfer_receipts')->where('idempotency_key', $key)->lockForUpdate()->first();
            abort_unless($receipt && (int) $receipt->actor_id === $context->userId && hash_equals($receipt->payload_hash, $hash), 409);
            if ($receipt->destination_batch_id !== null) {
                return (string) $receipt->destination_batch_id;
            }
            if ($this->closing->businessDate() !== $data['business_date']) {
                throw ValidationException::withMessages(['business_date' => 'Business day changed; synchronize and review.']);
            }
            $locations = StockLocation::query()->whereIn('id', [$data['source_location_id'], $data['destination_location_id']])
                ->where('is_active', true)->whereHas('branch', fn ($q) => $q->where('is_active', true))->orderBy('id')->get()->keyBy('id');
            if ($locations->count() !== 2) {
                throw ValidationException::withMessages(['location' => 'Both stock locations must be active.']);
            }
            $source = $locations[$data['source_location_id']];
            $destination = $locations[$data['destination_location_id']];
            if ($this->closing->salesBlocked($source, $data['business_date']) || $this->closing->salesBlocked($destination, $data['business_date'])) {
                throw ValidationException::withMessages(['location' => 'A stock location business day is closed.']);
            }
            $batch = ProductBatch::query()->where('stock_location_id', $source->id)->lockForUpdate()->findOrFail($data['batch_id']);
            $quantity = BigDecimal::of($data['quantity']);
            $available = BigDecimal::of($batch->available_quantity);
            if (! $batch->isSellable() || ! $available->isEqualTo(BigDecimal::of($data['expected_quantity'])) || $quantity->isGreaterThan($available)) {
                throw ValidationException::withMessages(['quantity' => 'Available sellable stock changed; synchronize and review.']);
            }
            // A distinct destination lot preserves the original supplier,
            // acquisition cost and dates; never merge unrelated batches.
            $target = ProductBatch::query()->create([
                'medicine_id' => $batch->medicine_id, 'supplier_id' => $batch->supplier_id,
                'purchase_order_id' => $batch->purchase_order_id, 'goods_receipt_id' => $batch->goods_receipt_id,
                'branch_id' => $destination->branch_id, 'stock_location_id' => $destination->id,
                'batch_number' => $batch->batch_number, 'batch_key' => 'transfer:'.$key,
                'manufactured_at' => $batch->manufactured_at, 'expires_at' => $batch->expires_at, 'status' => 'active',
                'received_quantity' => '0', 'available_quantity' => '0', 'purchase_cost' => $batch->purchase_cost, 'sale_price' => $batch->sale_price,
            ]);
            $metadata = ['source_batch_id' => $batch->id, 'destination_batch_id' => $target->id, 'source_location_id' => $source->id, 'destination_location_id' => $destination->id];
            $this->movements->record($batch, (string) $quantity->negated(), 'transfer_out', self::class, $key, 'transfer:'.$key.':out', $context->userId, reason: $data['reason'], unitCost: $batch->purchase_cost, metadata: $metadata);
            $this->movements->record($target, (string) $quantity, 'transfer_in', self::class, $key, 'transfer:'.$key.':in', $context->userId, reason: $data['reason'], unitCost: $batch->purchase_cost, metadata: $metadata);
            $value = $quantity->multipliedBy(BigDecimal::of($batch->purchase_cost))->toScale(4, RoundingMode::HalfUp);
            if ($value->isPositive()) {
                $account = $this->accounts->account('inventory');
                $this->ledger->post([
                    'business_date' => $data['business_date'], 'currency' => 'AFN', 'source_type' => self::class, 'source_id' => $key, 'source_event' => 'transferred',
                    'idempotency_key' => 'accounting:stock-transfer:'.$key, 'description' => 'Inventory transfer '.$key, 'posted_by' => $context->userId,
                ], [
                    ['account' => $account, 'debit' => (string) $value, 'stock_location_id' => $destination->id],
                    ['account' => $account, 'credit' => (string) $value, 'stock_location_id' => $source->id],
                ]);
            }
            DB::table('mobile_stock_transfer_receipts')->where('idempotency_key', $key)->update(['destination_batch_id' => $target->id, 'updated_at' => now()]);

            return (string) $target->id;
        }));
    }
}
