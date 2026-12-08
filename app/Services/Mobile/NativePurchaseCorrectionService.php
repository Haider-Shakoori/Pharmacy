<?php

namespace App\Services\Mobile;

use App\Models\GoodsReceipt;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Services\Branches\BranchScopeService;
use App\Services\DailyClosing\DailyClosingService;
use App\Services\Purchasing\ReverseUnpaidPurchase;
use App\Services\Sync\SyncAccessContext;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Atomic reversal and linked draft; never overwrites an original posted receipt. */
final class NativePurchaseCorrectionService
{
    public function __construct(
        private readonly ReverseUnpaidPurchase $reversal,
        private readonly BranchScopeService $scopes,
        private readonly DailyClosingService $closing,
    ) {}

    public function post(SyncAccessContext $context, string $key, array $payload): string
    {
        abort_unless(config('pharmacy.native_purchase_correction_v1') === true, 409);
        abort_unless(tenancy()->initialized && (string) tenant()->id === (string) $context->tenant->id, 403);
        $permissions = ['inventory.adjust', 'purchases.manage', 'accounting.manage'];
        abort_unless(array_diff($permissions, $context->permissions) === [], 403);
        $data = Validator::make($payload, [
            'idempotency_key' => ['required', 'uuid', Rule::in([$key])],
            'actor_id' => ['required', 'string', Rule::in([(string) $context->userId])],
            'scope_revision' => ['required', 'string', 'max:128'],
            'order_id' => ['required', 'string', 'max:64'],
            'invoice_id' => ['required', 'string', 'max:64'],
            'supplier_id' => ['required', 'string', 'max:64'],
            'location_id' => ['required', 'string', 'max:64'],
            'business_date' => ['required', 'date_format:Y-m-d'],
            'expected_total' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
            'expected_receipt_ids' => ['required', 'array', 'min:1', 'max:250'],
            'expected_receipt_ids.*' => ['required', 'string', 'max:64', 'distinct'],
            'reason' => ['required', 'string', 'max:200'],
        ])->validate();
        $data['expected_total'] = (string) BigDecimal::of($data['expected_total'])->toScale(4);
        sort($data['expected_receipt_ids'], SORT_STRING);
        $identity = $data;
        unset($identity['scope_revision']);
        ksort($identity);
        $hash = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));

        return DB::connection('tenant')->transaction(function () use ($context, $data, $permissions, $key, $hash): string {
            $scope = $this->scopes->forUser($context->userId);
            abort_unless(array_diff($permissions, $scope['permissions']) === []
                && hash_equals($scope['revision'], $data['scope_revision'])
                && in_array($data['location_id'], $scope['location_ids'], true), 403);
            $order = PurchaseOrder::query()->where('supplier_id', $data['supplier_id'])->lockForUpdate()->findOrFail($data['order_id']);
            $location = StockLocation::query()->where('is_active', true)->lockForUpdate()->findOrFail($data['location_id']);
            abort_unless((string) $order->stock_location_id === $data['location_id']
                && in_array($location->branch_id, $scope['branch_ids'], true), 403);
            $invoice = PurchaseInvoice::query()->where('purchase_order_id', $order->id)
                ->where('supplier_id', $data['supplier_id'])->lockForUpdate()->findOrFail($data['invoice_id']);
            $receipts = $order->receipts()->lockForUpdate()->get();
            $receiptIds = $receipts->pluck('id')->map(fn ($id) => (string) $id)->sort(SORT_STRING)->values()->all();
            abort_unless($receiptIds === $data['expected_receipt_ids']
                && $receipts->every(fn ($receipt) => (string) $receipt->stock_location_id === $data['location_id']
                    && (string) $receipt->supplier_id === $data['supplier_id'])
                && in_array((string) $invoice->goods_receipt_id, $receiptIds, true), 403);

            $number = 'PO-COR-'.strtoupper($key);
            $existing = PurchaseOrder::query()->where('number', $number)->lockForUpdate()->first();
            if ($existing !== null) {
                $marker = StockMovement::query()->where('movement_type', 'purchase_return')
                    ->where('source_type', GoodsReceipt::class)->whereIn('source_id', $receiptIds)
                    ->where('metadata->native_correction_key', $key)->first();
                abort_unless($marker !== null && (int) $marker->actor_id === $context->userId
                    && ($marker->metadata['native_correction_hash'] ?? null) === $hash
                    && ($marker->metadata['replacement_order_id'] ?? null) === $existing->id
                    && (string) $existing->stock_location_id === $data['location_id']
                    && (string) $existing->supplier_id === $data['supplier_id'], 409);

                return (string) $existing->id;
            }

            if ($order->currency !== 'AFN' || $invoice->currency !== 'AFN'
                || ! BigDecimal::of($order->grand_total)->isEqualTo($data['expected_total'])
                || ! BigDecimal::of($invoice->grand_total)->isEqualTo($data['expected_total'])
                || $this->closing->businessDate() !== $data['business_date']) {
                throw ValidationException::withMessages(['purchase_correction' => 'Original amount or business date changed. Synchronize and review.']);
            }
            $sourceLines = $order->lines()->lockForUpdate()->get();
            $movementKeys = [];
            foreach ($receipts as $receipt) {
                foreach ($receipt->lines()->get() as $line) {
                    $original = StockMovement::query()->where('idempotency_key', "grn:{$receipt->id}:{$line->id}")->firstOrFail();
                    $batch = ProductBatch::query()->where('stock_location_id', $location->id)
                        ->where('branch_id', $location->branch_id)->where('supplier_id', $data['supplier_id'])
                        ->where('medicine_id', $line->medicine_id)->lockForUpdate()->findOrFail($original->product_batch_id);
                    abort_unless($batch->status !== 'recalled', 409);
                    $movementKeys[] = "purchase-reversal:{$receipt->id}:{$line->id}";
                }
            }
            abort_unless($sourceLines->isNotEmpty() && $movementKeys !== [], 409);
            $this->reversal->reverse($order, $data['reason'], $context->userId);
            $replacement = PurchaseOrder::query()->create([
                'supplier_id' => $order->supplier_id,
                'stock_location_id' => $location->id,
                'number' => $number,
                'status' => 'draft',
                'order_date' => $data['business_date'],
                'expected_date' => null,
                'currency' => $order->currency,
                'subtotal' => $order->subtotal,
                'discount_total' => $order->discount_total,
                'landed_cost_total' => $order->landed_cost_total,
                'grand_total' => $order->grand_total,
                'notes' => 'Correction of '.$order->number,
                'created_by' => $context->userId,
            ]);
            foreach ($sourceLines as $line) {
                $replacement->lines()->create($line->only([
                    'medicine_id', 'description', 'ordered_quantity', 'unit_cost',
                    'discount_amount', 'landed_cost_allocated', 'line_total',
                ]) + ['received_quantity' => '0.0000']);
            }
            foreach ($movementKeys as $movementKey) {
                $movement = StockMovement::query()->where('idempotency_key', $movementKey)->lockForUpdate()->firstOrFail();
                $movement->update(['metadata' => array_merge($movement->metadata ?? [], [
                    'native_correction_key' => $key,
                    'native_correction_hash' => $hash,
                    'replacement_order_id' => $replacement->id,
                ])]);
            }

            return (string) $replacement->id;
        }, 3);
    }
}
