<?php

namespace App\Services\Mobile;

use App\Models\GoodsReceiptLine;
use App\Models\JournalEntry;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Services\Branches\BranchScopeService;
use App\Services\DailyClosing\DailyClosingService;
use App\Services\Purchasing\RecordPurchaseReturn;
use App\Services\Sync\SyncAccessContext;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Server-authoritative native return; never post local client-calculated money directly. */
final class NativePurchaseReturnService
{
    public function __construct(
        private readonly RecordPurchaseReturn $returns,
        private readonly BranchScopeService $scopes,
        private readonly DailyClosingService $closing,
    ) {}

    public function post(SyncAccessContext $context, string $key, array $payload): string
    {
        return $this->execute($context, $key, $payload, false);
    }

    public function preview(SyncAccessContext $context, array $payload): array
    {
        return $this->execute($context, '', $payload, true);
    }

    private function execute(SyncAccessContext $context, string $key, array $payload, bool $preview): string|array
    {
        abort_unless(config('pharmacy.native_purchase_return_v1') === true, 409);
        abort_unless(tenancy()->initialized && (string) tenant()->id === (string) $context->tenant->id, 403);
        $permissions = ['inventory.adjust', 'purchases.manage', 'accounting.manage'];
        $money = ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999'];
        $data = Validator::make($payload, [
            ...($preview ? [] : ['idempotency_key' => ['required', 'uuid', Rule::in([$key])]]),
            'actor_id' => ['required', 'string', Rule::in([(string) $context->userId])],
            'scope_revision' => ['required', 'string', 'max:128'],
            'order_id' => ['required', 'string', 'max:64'],
            'invoice_id' => ['required', 'string', 'max:64'],
            'receipt_line_id' => ['required', 'string', 'max:64'],
            'supplier_id' => ['required', 'string', 'max:64'],
            'batch_id' => ['required', 'string', 'max:64'],
            'location_id' => ['required', 'string', 'max:64'],
            'business_date' => ['required', 'date_format:Y-m-d'],
            'quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
            ...($preview ? [] : [
                'expected_quantity' => $money,
                'expected_total' => $money,
                'expected_paid' => $money,
                'expected_due' => $money,
                'expected_credit' => $money,
                'expected_inventory_value' => $money,
                'confirmed_refund' => $money,
            ]),
            'landed_cost_treatment' => ['required', Rule::in(['refundable', 'non_refundable'])],
            ...($preview ? [] : [
                'settlement_method' => ['required', Rule::in(['bank', 'cash', 'credit'])],
                'refund_reference' => ['nullable', 'string', 'max:160'],
                'reason' => ['required', 'string', 'max:200'],
            ]),
        ])->validate();
        if (! $preview && BigDecimal::of($data['confirmed_refund'])->isPositive()) {
            $permissions[] = 'purchases.pay';
        }
        abort_unless(array_diff($permissions, $context->permissions) === [], 403);
        foreach (['quantity', 'expected_quantity', 'expected_total', 'expected_paid', 'expected_due', 'expected_credit', 'expected_inventory_value', 'confirmed_refund'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = (string) BigDecimal::of($data[$field])->toScale(4);
            }
        }
        $data['refund_reference'] = $data['refund_reference'] ?? null;
        // Scope revision is an authorization assertion, not business identity.
        $identity = $data;
        unset($identity['scope_revision']);
        ksort($identity);
        $data['native_request_hash'] = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));

        return DB::connection('tenant')->transaction(function () use ($context, $data, $permissions, $key, $preview): string|array {
            $scope = $this->scopes->forUser($context->userId);
            abort_unless(array_diff($permissions, $scope['permissions']) === []
                && hash_equals($scope['revision'], $data['scope_revision'])
                && in_array($data['location_id'], $scope['location_ids'], true), 403);
            $order = PurchaseOrder::query()->where('supplier_id', $data['supplier_id'])->lockForUpdate()->findOrFail($data['order_id']);
            $invoice = PurchaseInvoice::query()->where('purchase_order_id', $order->id)
                ->where('supplier_id', $data['supplier_id'])->lockForUpdate()->findOrFail($data['invoice_id']);
            $line = GoodsReceiptLine::query()->with('receipt')->findOrFail($data['receipt_line_id']);
            $receipt = $line->receipt;
            $location = StockLocation::query()->where('is_active', true)->lockForUpdate()->findOrFail($data['location_id']);
            $original = StockMovement::query()->where('idempotency_key', "grn:{$receipt->id}:{$line->id}")->firstOrFail();
            $batch = ProductBatch::query()->where('stock_location_id', $location->id)
                ->where('branch_id', $location->branch_id)->lockForUpdate()->findOrFail($data['batch_id']);
            abort_unless(in_array($location->branch_id, $scope['branch_ids'], true)
                && (string) $receipt->purchase_order_id === (string) $order->id
                && (string) $receipt->supplier_id === $data['supplier_id']
                && (string) $receipt->stock_location_id === $data['location_id']
                && (string) $invoice->goods_receipt_id === (string) $receipt->id
                && (string) $original->product_batch_id === (string) $batch->id
                && (string) $batch->supplier_id === $data['supplier_id']
                && (string) $batch->medicine_id === (string) $line->medicine_id, 403);

            $existing = $preview ? null : StockMovement::query()->where('idempotency_key', 'supplier-return:'.$key)->first();
            if ($existing !== null) {
                abort_unless((int) $existing->actor_id === $context->userId
                    && ($existing->metadata['native_request_hash'] ?? null) === $data['native_request_hash'], 409);

                return (string) $existing->id;
            }
            if ($this->closing->businessDate() !== $data['business_date'] || $batch->status === 'recalled'
                || ! JournalEntry::query()->where('source_type', PurchaseInvoice::class)
                    ->where('source_id', $invoice->id)->where('source_event', 'recorded')->where('status', 'posted')->exists()) {
                throw ValidationException::withMessages(['purchase_return' => 'Original journal, stock status or business date requires reconciliation.']);
            }
            if ($preview) {
                return [
                    ...$this->returns->preview($order, $data, $context->userId),
                    'scope_revision' => $scope['revision'],
                ];
            }
            $this->returns->record($order, $data, $context->userId);

            return (string) StockMovement::query()->where('idempotency_key', 'supplier-return:'.$key)->firstOrFail()->id;
        }, 3);
    }
}
