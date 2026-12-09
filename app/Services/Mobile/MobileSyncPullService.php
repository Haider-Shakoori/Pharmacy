<?php

namespace App\Services\Mobile;

use App\Models\Branch;
use App\Models\BranchStockTransfer;
use App\Models\CashierShift;
use App\Models\Customer;
use App\Models\CustomerSettlement;
use App\Models\DailyClosing;
use App\Models\Expense;
use App\Models\GoodsReceipt;
use App\Models\InventoryAdjustment;
use App\Models\Medicine;
use App\Models\Permission;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Sale;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Services\Branches\BranchSyncGateway;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class MobileSyncPullService
{
    public function __construct(
        private readonly MobileSyncCursor $cursors,
    ) {}

    public function pull(
        MobileAccessContext $context,
        string $stream,
        ?string $cursor,
        int $limit,
        ?array $branchScope = null,
        ?string $cursorBinding = null,
        bool $replayBoundary = false,
    ): array {
        if ($stream === 'branch_transfers') {
            if ($branchScope === null || $cursorBinding === null) {
                throw ValidationException::withMessages(['stream' => 'Branch scope is required for transfers.']);
            }
            $sequence = $this->cursors->decodeTransferSequence($cursor, $cursorBinding);

            return $context->tenant->run(function () use ($branchScope, $cursorBinding, $sequence, $limit, $cursor): array {
                $pageSize = max(1, min($limit, (int) config('pharmacy.performance.sync_max_page_size', 250)));
                $query = BranchStockTransfer::query()->with('lines')->where('change_sequence', '>', $sequence);
                BranchSyncGateway::filter($query, 'branch_transfers', $branchScope);
                $rows = $query->orderBy('change_sequence')->limit($pageSize + 1)->get();
                $page = $rows->take($pageSize)->values();

                return [
                    'stream' => 'branch_transfers', 'data' => $this->map('branch_transfers', $page),
                    'next_cursor' => $page->isEmpty() ? $cursor : $this->cursors->encodeTransferSequence((int) $page->last()->change_sequence, $cursorBinding),
                    'has_more' => $rows->count() > $pageSize,
                ];
            });
        }
        $decoded = $this->cursors->decode($cursor, $cursorBinding);
        if ($replayBoundary && $cursor !== null) {
            $decoded['updated_at'] = $decoded['updated_at']->subSeconds(2);
            $decoded['id'] = '';
        }
        $maxPageSize = (int) config('pharmacy.performance.sync_max_page_size', 250);
        $limit = max(1, min($limit, $maxPageSize));

        return $context->tenant->run(function () use (
            $stream,
            $cursor,
            $decoded,
            $limit,
            $branchScope,
            $cursorBinding,
        ): array {
            $query = match ($stream) {
                'branches' => Branch::query()->select([
                    'id',
                    'code',
                    'name',
                    'address',
                    'is_default',
                    'is_active',
                    'created_at',
                    'updated_at',
                ]),
                'stock_locations' => StockLocation::query()->select([
                    'id',
                    'branch_id',
                    'code',
                    'name',
                    'kind',
                    'is_default',
                    'is_active',
                    'created_at',
                    'updated_at',
                ]),
                'medicines' => Medicine::query()->select([
                    'id',
                    'desktop_source_id',
                    'medicine_category_id',
                    'manufacturer_id',
                    'medicine_code',
                    'barcode',
                    'brand_name',
                    'generic_name',
                    'strength',
                    'dosage_form',
                    'purchase_unit',
                    'sale_unit',
                    'units_per_purchase_unit',
                    'reorder_level',
                    'prescription_required',
                    'batch_tracking_required',
                    'expiry_tracking_required',
                    'is_active',
                    'notes',
                    'created_at',
                    'updated_at',
                ]),
                'stock_movements' => StockMovement::query()->select([
                    'id', 'product_batch_id', 'medicine_id', 'stock_location_id', 'movement_type', 'quantity_delta',
                    'balance_after', 'source_type', 'source_id', 'occurred_at', 'created_at', 'updated_at',
                ]),
                'inventory_adjustments' => InventoryAdjustment::query()
                    ->with('lines')
                    ->select([
                        'id', 'number', 'stock_location_id', 'reason_code', 'status',
                        'notes', 'created_by', 'posted_by', 'posted_at', 'created_at', 'updated_at',
                    ]),
                'expenses' => Expense::query()
                    ->select([
                        'id', 'expense_number', 'expense_account_id', 'payment_account_id',
                        'stock_location_id', 'business_date', 'currency', 'amount', 'payee',
                        'reference', 'notes', 'status', 'idempotency_key', 'created_by',
                        'posted_at', 'reversed_at', 'created_at', 'updated_at',
                    ]),
                'cashier_shifts' => CashierShift::query()
                    ->select([
                        'id', 'stock_location_id', 'user_id', 'business_date', 'status',
                        'opening_cash', 'expected_cash', 'counted_cash', 'variance',
                        'opened_at', 'closed_at', 'closing_notes', 'created_at', 'updated_at',
                    ]),
                'daily_closings' => DailyClosing::query()
                    ->with('events')
                    ->select([
                        'id', 'stock_location_id', 'business_date', 'status', 'gross_sales',
                        'discount_total', 'returns_total', 'cash_collected', 'bank_collected',
                        'mobile_collected', 'credit_sales', 'opening_cash', 'expected_cash',
                        'counted_cash', 'variance', 'finalized_by', 'approved_by', 'reopened_by',
                        'finalized_at', 'approved_at', 'reopened_at', 'closing_notes',
                        'reopen_reason', 'created_at', 'updated_at',
                    ]),
                'inventory' => ProductBatch::query()->select([
                    'id',
                    'medicine_id',
                    'supplier_id',
                    'purchase_order_id',
                    'goods_receipt_id',
                    'branch_id',
                    'stock_location_id',
                    'batch_number',
                    'batch_key',
                    'manufactured_at',
                    'expires_at',
                    'available_quantity',
                    'received_quantity',
                    'sale_price',
                    'purchase_cost',
                    'status',
                    'last_movement_at',
                    'created_at',
                    'updated_at',
                ]),
                'sales' => Sale::query()
                    ->with(['lines', 'payments'])
                    ->select([
                        'id', 'sale_number', 'stock_location_id', 'customer_id',
                        'prescription_reference', 'prescriber_name', 'prescription_date',
                        'business_date', 'status', 'currency', 'subtotal', 'discount_total',
                        'tax_total', 'grand_total', 'paid_total', 'due_total', 'change_total',
                        'payment_status', 'idempotency_key', 'notes', 'created_by',
                        'held_at', 'completed_at', 'created_at', 'updated_at',
                    ]),
                'customer_settlements' => CustomerSettlement::query()
                    ->with(['sale:id,customer_id,stock_location_id', 'paymentJournal:id,source_id,source_type,source_event,status'])
                    ->select(['id', 'sale_id', 'method', 'amount', 'currency', 'business_date', 'paid_at', 'created_at', 'updated_at']),
                'supplier_payments' => SupplierPayment::query()
                    ->with('paymentJournal:id,source_id,source_type,source_event,status')
                    ->select([
                        'id', 'purchase_invoice_id', 'supplier_id', 'payment_number', 'amount',
                        'currency', 'stock_location_id', 'method', 'reference', 'paid_at',
                        'idempotency_key', 'created_by', 'notes', 'created_at', 'updated_at',
                    ]),
                'purchase_invoices' => PurchaseInvoice::query()
                    ->with('goodsReceipt:id,stock_location_id')
                    ->select([
                        'id', 'supplier_id', 'purchase_order_id', 'goods_receipt_id',
                        'invoice_number', 'supplier_invoice_number', 'invoice_date', 'due_date',
                        'currency', 'status', 'subtotal', 'discount_total', 'landed_cost_total',
                        'grand_total', 'paid_total', 'balance_due', 'created_by', 'notes',
                        'created_at', 'updated_at',
                    ]),
                'goods_receipts' => GoodsReceipt::query()->with('lines')->select([
                    'id', 'purchase_order_id', 'supplier_id', 'stock_location_id', 'receipt_number',
                    'status', 'received_at', 'inventory_posted_at', 'created_at', 'updated_at',
                ]),
                'purchase_orders' => PurchaseOrder::query()
                    ->with(['lines' => fn ($query) => $query->with('medicine:id,batch_tracking_required,expiry_tracking_required')])
                    ->select([
                        'id', 'supplier_id', 'stock_location_id', 'number', 'status', 'order_date',
                        'expected_date', 'currency', 'subtotal', 'discount_total',
                        'landed_cost_total', 'grand_total', 'notes', 'created_at',
                        'updated_at',
                    ]),
                'suppliers' => Supplier::query()->select([
                    'id',
                    'code',
                    'name',
                    'contact_person',
                    'phone',
                    'whatsapp',
                    'email',
                    'address',
                    'city',
                    'province',
                    'payment_terms_days',
                    'is_active',
                    'notes',
                    'created_at',
                    'updated_at',
                ]),
                'customers' => Customer::query()->select([
                    'id',
                    'desktop_source_id',
                    'name',
                    'phone',
                    'email',
                    'credit_limit',
                    'is_active',
                    'notes',
                    'created_at',
                    'updated_at',
                ]),
                'permissions' => Permission::query()->select([
                    'id',
                    'code',
                    'name',
                    'description',
                    'created_at',
                    'updated_at',
                ]),
                'roles' => Role::query()
                    ->with('permissions:id,code,name,description')
                    ->withCount('users')
                    ->select([
                        'id',
                        'name',
                        'code',
                        'is_system',
                        'created_at',
                        'updated_at',
                    ]),
                'users' => User::query()
                    ->with([
                        'roles:id,name,code',
                        'roles.permissions:id,code,name,description',
                    ])
                    ->select([
                        'id',
                        'name',
                        'email',
                        'is_active',
                        'created_at',
                        'updated_at',
                    ]),
                default => throw ValidationException::withMessages([
                    'stream' => 'The synchronization stream is not supported.',
                ]),
            };

            if ($branchScope !== null) {
                BranchSyncGateway::filter($query, $stream, $branchScope);
            }

            $this->afterCursor(
                $query,
                $decoded['updated_at'],
                $decoded['id'],
            );

            $rows = $query
                ->orderBy('updated_at')
                ->orderBy('id')
                ->limit($limit + 1)
                ->get();

            $hasMore = $rows->count() > $limit;
            $page = $rows->take($limit)->values();
            $last = $page->last();

            return [
                'stream' => $stream,
                'data' => $this->map($stream, $page),
                'next_cursor' => $last === null
                    ? $cursor
                    : $this->cursors->encode($last, $cursorBinding),
                'has_more' => $hasMore,
            ];
        });
    }

    private function afterCursor(
        Builder $query,
        object $updatedAt,
        string $id,
    ): void {
        // Tenant timestamps are stored in the application timezone, while
        // cursor timestamps are ISO-8601 UTC. Compare in the database timezone
        // to avoid replaying the previous page when the offset is nonzero.
        $cursorTimestamp = $updatedAt
            ->setTimezone(config('app.timezone'))
            ->format('Y-m-d H:i:s');
        $query->where(function (Builder $query) use ($cursorTimestamp, $id): void {
            $query
                ->where('updated_at', '>', $cursorTimestamp)
                ->orWhere(function (Builder $query) use ($cursorTimestamp, $id): void {
                    $query
                        ->where('updated_at', '=', $cursorTimestamp)
                        ->where('id', '>', $id);
                });
        });
    }

    private function map(string $stream, Collection $rows): array
    {
        return $rows
            ->map(fn ($row): array => match ($stream) {
                'branch_transfers' => [
                    'id' => $row->id, 'source_location_id' => $row->source_location_id, 'destination_location_id' => $row->destination_location_id,
                    'status' => $row->status, 'notes' => $row->notes, 'created_by' => (string) $row->created_by,
                    'lines' => $row->lines->map(fn ($line) => [
                        'id' => $line->id, 'source_batch_id' => $line->source_batch_id, 'destination_batch_id' => $line->destination_batch_id,
                        'quantity' => (string) $line->quantity, 'received_quantity' => (string) $line->received_quantity,
                        'in_transit_quantity' => in_array($row->status, ['in_transit', 'partially_received'], true) ? (string) BigDecimal::of($line->quantity)->minus($line->received_quantity) : '0.0000',
                        'batch_snapshot' => $line->batch_snapshot,
                    ])->all(),
                    'is_deleted' => false, 'server_created_at' => $row->created_at->toISOString(), 'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'branches' => [
                    'id' => $row->id,
                    'code' => $row->code,
                    'name' => $row->name,
                    'address' => $row->address,
                    'is_default' => (bool) $row->is_default,
                    'is_active' => (bool) $row->is_active,
                    'is_deleted' => false,
                    'server_created_at' => $row->created_at->toISOString(),
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'stock_locations' => [
                    'id' => $row->id,
                    'branch_id' => $row->branch_id,
                    'code' => $row->code,
                    'name' => $row->name,
                    'kind' => $row->kind,
                    'is_default' => (bool) $row->is_default,
                    'is_active' => (bool) $row->is_active,
                    'is_deleted' => false,
                    'server_created_at' => $row->created_at->toISOString(),
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'medicines' => [
                    'id' => $row->id,
                    'desktop_source_id' => $row->desktop_source_id,
                    'medicine_category_id' => $row->medicine_category_id,
                    'manufacturer_id' => $row->manufacturer_id,
                    'medicine_code' => $row->medicine_code,
                    'barcode' => $row->barcode,
                    'brand_name' => $row->brand_name,
                    'generic_name' => $row->generic_name,
                    'strength' => $row->strength,
                    'dosage_form' => $row->dosage_form,
                    'purchase_unit' => $row->purchase_unit,
                    'sale_unit' => $row->sale_unit,
                    'units_per_purchase_unit' => (string) $row->units_per_purchase_unit,
                    'reorder_level' => (string) $row->reorder_level,
                    'prescription_required' => (bool) $row->prescription_required,
                    'batch_tracking_required' => (bool) $row->batch_tracking_required,
                    'expiry_tracking_required' => (bool) $row->expiry_tracking_required,
                    'is_active' => (bool) $row->is_active,
                    'notes' => $row->notes,
                    'is_deleted' => false,
                    'server_created_at' => $row->created_at->toISOString(),
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'stock_movements' => [
                    'id' => (string) $row->id,
                    'batch_id' => (string) $row->product_batch_id,
                    'medicine_id' => (string) $row->medicine_id,
                    'stock_location_id' => (string) $row->stock_location_id,
                    'movement_type' => $row->movement_type,
                    'quantity_delta' => (string) $row->quantity_delta,
                    'balance_after' => (string) $row->balance_after,
                    'source_id' => (string) $row->source_id,
                    'occurred_at' => $row->occurred_at->toISOString(),
                    'is_deleted' => false,
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'inventory_adjustments' => [
                    'id' => $row->id,
                    'number' => $row->number,
                    'stock_location_id' => $row->stock_location_id,
                    'reason_code' => $row->reason_code,
                    'status' => $row->status,
                    'notes' => $row->notes,
                    'created_by' => $row->created_by,
                    'posted_by' => $row->posted_by,
                    'posted_at' => $row->posted_at?->toISOString(),
                    'lines' => $row->lines->map(fn ($line): array => [
                        'id' => $line->id,
                        'inventory_adjustment_id' => $line->inventory_adjustment_id,
                        'product_batch_id' => $line->product_batch_id,
                        'quantity_delta' => (string) $line->quantity_delta,
                        'reason' => $line->reason,
                    ])->all(),
                    'is_deleted' => false,
                    'server_created_at' => $row->created_at->toISOString(),
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'expenses' => [
                    'id' => $row->id, 'expense_number' => $row->expense_number,
                    'expense_account_id' => $row->expense_account_id,
                    'payment_account_id' => $row->payment_account_id,
                    'stock_location_id' => $row->stock_location_id,
                    'business_date' => $row->business_date?->toDateString(),
                    'currency' => $row->currency, 'amount' => (string) $row->amount,
                    'payee' => $row->payee, 'reference' => $row->reference,
                    'notes' => $row->notes, 'status' => $row->status,
                    'idempotency_key' => $row->idempotency_key,
                    'created_by' => $row->created_by,
                    'posted_at' => $row->posted_at?->toISOString(),
                    'reversed_at' => $row->reversed_at?->toISOString(),
                    'is_deleted' => false,
                    'server_created_at' => $row->created_at->toISOString(),
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'cashier_shifts' => [
                    'id' => $row->id, 'stock_location_id' => $row->stock_location_id,
                    'user_id' => (string) $row->user_id, 'business_date' => $row->business_date?->toDateString(),
                    'status' => $row->status, 'opening_cash' => (string) $row->opening_cash,
                    'expected_cash' => $row->expected_cash === null ? null : (string) $row->expected_cash,
                    'counted_cash' => $row->counted_cash === null ? null : (string) $row->counted_cash,
                    'variance' => $row->variance === null ? null : (string) $row->variance,
                    'opened_at' => $row->opened_at?->toISOString(),
                    'closed_at' => $row->closed_at?->toISOString(),
                    'closing_notes' => $row->closing_notes,
                    'is_deleted' => false,
                    'server_created_at' => $row->created_at->toISOString(),
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'daily_closings' => [
                    'id' => $row->id, 'stock_location_id' => $row->stock_location_id,
                    'business_date' => $row->business_date?->toDateString(),
                    'status' => $row->status, 'gross_sales' => (string) $row->gross_sales,
                    'discount_total' => (string) $row->discount_total,
                    'returns_total' => (string) $row->returns_total,
                    'cash_collected' => (string) $row->cash_collected,
                    'bank_collected' => (string) $row->bank_collected,
                    'mobile_collected' => (string) $row->mobile_collected,
                    'credit_sales' => (string) $row->credit_sales,
                    'opening_cash' => (string) $row->opening_cash,
                    'expected_cash' => (string) $row->expected_cash,
                    'counted_cash' => $row->counted_cash === null ? null : (string) $row->counted_cash,
                    'variance' => $row->variance === null ? null : (string) $row->variance,
                    'finalized_by' => $row->finalized_by, 'approved_by' => $row->approved_by,
                    'reopened_by' => $row->reopened_by,
                    'finalized_at' => $row->finalized_at?->toISOString(),
                    'approved_at' => $row->approved_at?->toISOString(),
                    'reopened_at' => $row->reopened_at?->toISOString(),
                    'closing_notes' => $row->closing_notes,
                    'reopen_reason' => $row->reopen_reason,
                    'events' => $row->events->map(fn ($event): array => [
                        'id' => $event->id, 'daily_closing_id' => $event->daily_closing_id,
                        'event_type' => $event->event_type, 'actor_id' => $event->actor_id,
                        'reason' => $event->reason, 'snapshot' => $event->snapshot,
                        'occurred_at' => $event->occurred_at?->toISOString(),
                    ])->all(),
                    'is_deleted' => false,
                    'server_created_at' => $row->created_at->toISOString(),
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'inventory' => [
                    'id' => $row->id,
                    'medicine_id' => $row->medicine_id,
                    'supplier_id' => $row->supplier_id,
                    'purchase_order_id' => $row->purchase_order_id,
                    'goods_receipt_id' => $row->goods_receipt_id,
                    'branch_id' => $row->branch_id,
                    'stock_location_id' => $row->stock_location_id,
                    'batch_number' => $row->batch_number ?? '',
                    'batch_key' => $row->batch_key,
                    'manufactured_at' => $row->manufactured_at?->toDateString(),
                    'expires_at' => $row->expires_at?->toDateString(),
                    'available_quantity' => (string) $row->available_quantity,
                    'received_quantity' => (string) $row->received_quantity,
                    'sale_price' => $row->sale_price === null
                        ? null
                        : (string) $row->sale_price,
                    'purchase_cost' => (string) $row->purchase_cost,
                    'status' => $row->status,
                    'last_movement_at' => $row->last_movement_at?->toISOString(),
                    'is_deleted' => false,
                    'server_created_at' => $row->created_at->toISOString(),
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'sales' => [
                    'id' => $row->id,
                    'sale_number' => $row->sale_number,
                    'stock_location_id' => $row->stock_location_id,
                    'customer_id' => $row->customer_id,
                    'prescription_reference' => $row->prescription_reference,
                    'prescriber_name' => $row->prescriber_name,
                    'prescription_date' => $row->prescription_date?->toDateString(),
                    'business_date' => $row->business_date?->toDateString(),
                    'status' => $row->status,
                    'currency' => $row->currency,
                    'subtotal' => (string) $row->subtotal,
                    'discount_total' => (string) $row->discount_total,
                    'tax_total' => (string) $row->tax_total,
                    'grand_total' => (string) $row->grand_total,
                    'paid_total' => (string) $row->paid_total,
                    'due_total' => (string) $row->due_total,
                    'change_total' => (string) $row->change_total,
                    'payment_status' => $row->payment_status,
                    'idempotency_key' => $row->idempotency_key,
                    'notes' => $row->notes,
                    'created_by' => $row->created_by,
                    'held_at' => $row->held_at?->toISOString(),
                    'completed_at' => $row->completed_at?->toISOString(),
                    'lines' => $row->lines->map(fn ($line): array => [
                        'id' => $line->id,
                        'sale_id' => $line->sale_id,
                        'medicine_id' => $line->medicine_id,
                        'description' => $line->description,
                        'sale_unit' => $line->sale_unit,
                        'quantity' => (string) $line->quantity,
                        'unit_price' => (string) $line->unit_price,
                        'discount_amount' => (string) $line->discount_amount,
                        'tax_amount' => (string) $line->tax_amount,
                        'line_total' => (string) $line->line_total,
                        'cost_total' => (string) $line->cost_total,
                        'prescription_required' => (bool) $line->prescription_required,
                        'created_at' => $line->created_at?->toISOString(),
                        'updated_at' => $line->updated_at?->toISOString(),
                    ])->all(),
                    'payments' => $row->payments->map(fn ($payment): array => [
                        'id' => $payment->id,
                        'sale_id' => $payment->sale_id,
                        'payment_number' => $payment->payment_number,
                        'method' => $payment->method,
                        'amount' => (string) $payment->amount,
                        'currency' => $payment->currency,
                        'reference' => $payment->reference,
                        'paid_at' => $payment->paid_at?->toISOString(),
                        'created_by' => $payment->created_by,
                        'created_at' => $payment->created_at?->toISOString(),
                        'updated_at' => $payment->updated_at?->toISOString(),
                    ])->all(),
                    'is_deleted' => false,
                    'server_created_at' => $row->created_at->toISOString(),
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'customer_settlements' => [
                    'stock_location_id' => $row->sale->stock_location_id,
                    'id' => (string) $row->id,
                    'sale_id' => (string) $row->sale_id,
                    'customer_id' => (string) $row->sale->customer_id,
                    'amount' => (string) $row->amount,
                    'currency' => $row->currency,
                    'method' => $row->method,
                    'paid_at' => $row->paid_at->toISOString(),
                    'is_deleted' => false,
                    'is_reversed' => $row->paymentJournal?->status === 'reversed',
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'supplier_payments' => [
                    'id' => $row->id,
                    'purchase_invoice_id' => $row->purchase_invoice_id,
                    'supplier_id' => $row->supplier_id,
                    'payment_number' => $row->payment_number,
                    'amount' => (string) $row->amount,
                    'currency' => $row->currency,
                    'stock_location_id' => $row->stock_location_id,
                    'method' => $row->method,
                    'reference' => $row->reference,
                    'paid_at' => $row->paid_at?->toISOString(),
                    'idempotency_key' => $row->idempotency_key,
                    'created_by' => $row->created_by,
                    'notes' => $row->notes,
                    'is_deleted' => false,
                    'is_reversed' => $row->paymentJournal?->status === 'reversed',
                    'server_created_at' => $row->created_at->toISOString(),
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'purchase_invoices' => [
                    'stock_location_id' => $row->goodsReceipt?->stock_location_id,
                    'id' => $row->id,
                    'supplier_id' => $row->supplier_id,
                    'purchase_order_id' => $row->purchase_order_id,
                    'goods_receipt_id' => $row->goods_receipt_id,
                    'invoice_number' => $row->invoice_number,
                    'supplier_invoice_number' => $row->supplier_invoice_number,
                    'invoice_date' => $row->invoice_date?->toDateString(),
                    'due_date' => $row->due_date?->toDateString(),
                    'currency' => $row->currency,
                    'status' => $row->status,
                    'subtotal' => (string) $row->subtotal,
                    'discount_total' => (string) $row->discount_total,
                    'landed_cost_total' => (string) $row->landed_cost_total,
                    'grand_total' => (string) $row->grand_total,
                    'paid_total' => (string) $row->paid_total,
                    'balance_due' => (string) $row->balance_due,
                    'created_by' => $row->created_by,
                    'notes' => $row->notes,
                    'is_deleted' => false,
                    'server_created_at' => $row->created_at->toISOString(),
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'goods_receipts' => [
                    'id' => $row->id, 'purchase_order_id' => $row->purchase_order_id,
                    'supplier_id' => $row->supplier_id, 'stock_location_id' => $row->stock_location_id,
                    'receipt_number' => $row->receipt_number, 'status' => $row->status,
                    'received_at' => $row->received_at?->toISOString(),
                    'inventory_posted_at' => $row->inventory_posted_at?->toISOString(),
                    'lines' => $row->lines->map(fn ($line): array => [
                        'id' => $line->id, 'purchase_order_line_id' => $line->purchase_order_line_id,
                        'medicine_id' => $line->medicine_id, 'received_quantity' => (string) $line->received_quantity,
                        'bonus_quantity' => (string) $line->bonus_quantity, 'batch_number' => $line->batch_number,
                        'expires_at' => $line->expires_at?->toDateString(), 'unit_cost' => (string) $line->unit_cost,
                        'sale_price' => (string) $line->sale_price,
                    ])->all(),
                    'is_deleted' => false, 'server_created_at' => $row->created_at->toISOString(),
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'purchase_orders' => [
                    'stock_location_id' => $row->stock_location_id,
                    'id' => $row->id,
                    'supplier_id' => $row->supplier_id,
                    'number' => $row->number,
                    'status' => $row->status,
                    'order_date' => $row->order_date?->toDateString(),
                    'expected_date' => $row->expected_date?->toDateString(),
                    'currency' => $row->currency,
                    'subtotal' => (string) $row->subtotal,
                    'discount_total' => (string) $row->discount_total,
                    'landed_cost_total' => (string) $row->landed_cost_total,
                    'grand_total' => (string) $row->grand_total,
                    'notes' => $row->notes,
                    'lines' => $row->lines->map(fn ($line): array => [
                        'id' => $line->id,
                        'medicine_id' => $line->medicine_id,
                        'batch_tracking_required' => (bool) $line->medicine?->batch_tracking_required,
                        'expiry_tracking_required' => (bool) $line->medicine?->expiry_tracking_required,
                        'description' => $line->description,
                        'ordered_quantity' => (string) $line->ordered_quantity,
                        'received_quantity' => (string) $line->received_quantity,
                        'unit_cost' => (string) $line->unit_cost,
                        'discount_amount' => (string) $line->discount_amount,
                        'landed_cost_allocated' => (string) $line->landed_cost_allocated,
                        'line_total' => (string) $line->line_total,
                    ])->all(),
                    'is_deleted' => false,
                    'server_created_at' => $row->created_at->toISOString(),
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'suppliers' => [
                    'id' => $row->id,
                    'code' => $row->code,
                    'name' => $row->name,
                    'contact_person' => $row->contact_person,
                    'phone' => $row->phone,
                    'whatsapp' => $row->whatsapp,
                    'email' => $row->email,
                    'address' => $row->address,
                    'city' => $row->city,
                    'province' => $row->province,
                    'payment_terms_days' => $row->payment_terms_days,
                    'is_active' => (bool) $row->is_active,
                    'notes' => $row->notes,
                    'is_deleted' => false,
                    'server_created_at' => $row->created_at->toISOString(),
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'customers' => [
                    'id' => $row->id,
                    'desktop_source_id' => $row->desktop_source_id,
                    'name' => $row->name,
                    'phone' => $row->phone,
                    'email' => $row->email,
                    'credit_limit' => (string) $row->credit_limit,
                    'is_active' => (bool) $row->is_active,
                    'notes' => $row->notes,
                    'is_deleted' => ! (bool) $row->is_active,
                    'server_created_at' => $row->created_at->toISOString(),
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'permissions' => [
                    'id' => (int) $row->id,
                    'code' => $row->code,
                    'name' => $row->name,
                    'description' => $row->description,
                    'is_deleted' => false,
                    'server_created_at' => $row->created_at->toISOString(),
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'roles' => [
                    'id' => (int) $row->id,
                    'name' => $row->name,
                    'code' => $row->code,
                    'is_system' => (bool) $row->is_system,
                    'users_count' => (int) $row->users_count,
                    'permissions' => $row->permissions
                        ->map(fn (Permission $permission): array => [
                            'id' => (int) $permission->id,
                            'code' => $permission->code,
                            'name' => $permission->name,
                            'description' => $permission->description,
                        ])->values()->all(),
                    'is_deleted' => false,
                    'server_created_at' => $row->created_at->toISOString(),
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
                'users' => [
                    'id' => (int) $row->id,
                    'name' => $row->name,
                    'email' => $row->email,
                    'is_active' => (bool) $row->is_active,
                    'roles' => $row->roles
                        ->map(fn (Role $role): array => [
                            'id' => (int) $role->id,
                            'name' => $role->name,
                            'code' => $role->code,
                        ])->values()->all(),
                    'permissions' => $row->roles
                        ->flatMap(fn (Role $role) => $role->permissions)
                        ->unique('id')
                        ->sortBy('code')
                        ->map(fn (Permission $permission): array => [
                            'id' => (int) $permission->id,
                            'code' => $permission->code,
                            'name' => $permission->name,
                            'description' => $permission->description,
                        ])->values()->all(),
                    'is_deleted' => false,
                    'server_created_at' => $row->created_at->toISOString(),
                    'server_updated_at' => $row->updated_at->toISOString(),
                ],
            })
            ->values()
            ->all();
    }
}
