<?php

namespace App\Services\Branches;

use App\Models\BranchStockTransfer;
use App\Models\CashierShift;
use App\Models\DailyClosing;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\DailyClosing\DailyClosingService;
use App\Services\Mobile\MobileAccessContext;
use App\Services\Mobile\NativePurchaseReturnService;
use App\Services\Settings\PharmacySettings;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

final class ConnectedWindowsStockWorkspace
{
    public function __construct(
        private readonly BranchScopeService $scopes,
        private readonly DailyClosingService $closing,
        private readonly NativePurchaseReturnService $returns,
    ) {}

    private function scope(MobileAccessContext $session, string $branch, string $location, string $revision): array
    {
        $scope = $this->scopes->forUser($session->userId);
        if (! hash_equals($scope['revision'], $revision)) {
            throw new HttpResponseException(response()->json(['code' => 'branch_scope_changed'], 409));
        }
        abort_unless(in_array($branch, $scope['branch_ids'], true)
            && collect($scope['locations'])->contains(fn ($item) => $item['id'] === $location && $item['branch_id'] === $branch), 403);

        return $scope;
    }

    private function identity(array $scope, string $branch, string $location): array
    {
        return [
            'schema_version' => 1, 'tenant_id' => $scope['tenant_id'], 'user_id' => $scope['user_id'],
            'branch_id' => $branch, 'stock_location_id' => $location, 'scope_revision' => $scope['revision'],
            'business_date' => $this->closing->businessDate(),
        ];
    }

    public function read(MobileAccessContext $session, string $branch, string $location, string $revision, string $search): array
    {
        $scope = $this->scope($session, $branch, $location, $revision);
        $inventory = in_array('inventory.adjust', $scope['permissions'], true);
        $purchases = in_array('purchases.manage', $scope['permissions'], true)
            && in_array('accounting.manage', $scope['permissions'], true);
        abort_unless($inventory || $purchases, 403);
        $batches = $inventory ? ProductBatch::query()->where('branch_id', $branch)->where('stock_location_id', $location)
            ->with('medicine:id,brand_name,medicine_code')
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query->where('batch_number', 'like', '%'.$search.'%')
                ->orWhereHas('medicine', fn ($query) => $query->where('brand_name', 'like', '%'.$search.'%')->orWhere('medicine_code', 'like', '%'.$search.'%'))))
            ->orderBy('id')->limit(51)->get() : collect();
        $invoices = $purchases ? PurchaseInvoice::query()
            ->whereHas('purchaseOrder', fn ($query) => $query->where('stock_location_id', $location))
            ->whereHas('goodsReceipt', fn ($query) => $query->where('stock_location_id', $location))
            ->when($search !== '', fn ($query) => $query->where('invoice_number', 'like', '%'.$search.'%'))
            ->orderByDesc('invoice_date')->orderByDesc('id')->limit(51)->get() : collect();

        return [
            ...$this->identity($scope, $branch, $location),
            'can_adjust' => $inventory,
            'can_manage_purchases' => $purchases,
            'adjustment_write_enabled' => $inventory && ConnectedWindowsWritePolicy::enabled('inventory.adjusted')
                && config('pharmacy.branch_management.desktop_adjustment_sync') === true,
            'purchase_write_enabled' => $inventory && $purchases && ConnectedWindowsWritePolicy::enabled('purchase.return.v1')
                && config('pharmacy.native_desktop_purchase_commands') === true,
            'write_off_enabled' => $inventory && ConnectedWindowsWritePolicy::enabled('mobile.inventory.write_off'),
            'customer_settlement_enabled' => ConnectedWindowsWritePolicy::enabled('mobile.customer.payment')
                && array_diff(['customers.manage', 'pos.sell'], $scope['permissions']) === [],
            'supplier_settlement_enabled' => ConnectedWindowsWritePolicy::enabled('mobile.supplier.payment')
                && array_diff(['purchases.manage', 'purchases.pay'], $scope['permissions']) === [],
            'batches_has_more' => $batches->count() > 50,
            'invoices_has_more' => $invoices->count() > 50,
            'batches' => $batches->take(50)->map(fn (ProductBatch $batch) => [
                'id' => $batch->id, 'medicine' => $batch->medicine?->brand_name ?? '', 'batch_number' => $batch->batch_number,
                'status' => $batch->status, 'available' => $batch->available_quantity, 'expires_at' => $batch->expires_at?->toDateString(),
            ])->values()->all(),
            'invoices' => $invoices->take(50)->map(fn (PurchaseInvoice $invoice) => [
                'id' => $invoice->id, 'number' => $invoice->invoice_number, 'order_id' => $invoice->purchase_order_id,
                'receipt_id' => $invoice->goods_receipt_id, 'supplier_id' => $invoice->supplier_id,
                'status' => $invoice->status, 'currency' => $invoice->currency, 'total' => $invoice->grand_total,
                'paid' => $invoice->paid_total, 'due' => $invoice->balance_due,
            ])->values()->all(),
        ];
    }

    public function administration(MobileAccessContext $session, string $branch, string $location, string $revision): array
    {
        $scope = $this->scope($session, $branch, $location, $revision);
        // Administration is tenant-wide, so assigned-branch users do not receive
        // another branch's directory or tenant-global configuration.
        abort_unless($scope['mode'] === 'all', 403);
        $users = in_array('users.manage', $scope['permissions'], true);
        $roles = in_array('roles.manage', $scope['permissions'], true);
        $settings = in_array('settings.manage', $scope['permissions'], true);
        abort_unless($users || $roles || $settings, 403);
        $directory = $users ? User::query()->with(['roles:id,code,name', 'branches:id,code,name'])
            ->orderBy('id')->limit(101)->get(['id', 'name', 'email', 'is_active', 'branch_access_mode']) : collect();
        $roleRows = $roles ? Role::query()->with('permissions:id,code')->orderBy('id')->limit(101)->get(['id', 'code', 'name', 'is_system']) : collect();
        $policy = $settings ? app(PharmacySettings::class) : null;

        return [
            ...$this->identity($scope, $branch, $location),
            'management_channel' => 'web',
            'can_edit_profile' => $settings && ConnectedWindowsWritePolicy::enabled('connected.settings.profile.v1'),
            'can_review_users' => $users, 'can_review_roles' => $roles, 'can_review_settings' => $settings,
            'users_has_more' => $directory->count() > 100, 'roles_has_more' => $roleRows->count() > 100,
            'users' => $directory->take(100)->map(fn (User $user) => [
                'id' => (string) $user->id, 'name' => $user->name, 'email' => $user->email, 'active' => $user->is_active,
                'branch_access_mode' => $user->branch_access_mode, 'roles' => $user->roles->pluck('code')->values()->all(),
                'branches' => $user->branches->map(fn ($item) => $item->only(['id', 'code', 'name']))->values()->all(),
            ])->values()->all(),
            'roles' => $roleRows->take(100)->map(fn (Role $role) => [
                'id' => (string) $role->id, 'code' => $role->code, 'name' => $role->name, 'system' => $role->is_system,
                'permissions' => $role->permissions->pluck('code')->sort()->values()->all(),
            ])->values()->all(),
            'settings' => $policy === null ? null : [
                'profile' => $policy->profile($session->tenant),
                'daily_closing' => $policy->dailyClosing($session->tenant),
                'inventory' => $policy->inventory($session->tenant),
                'sales' => $policy->sales($session->tenant),
            ],
        ];
    }

    public function detailedReport(MobileAccessContext $session, string $branch, string $location, string $revision, string $from, string $to, string $kind, ?string $after): array
    {
        $scope = $this->scope($session, $branch, $location, $revision);
        abort_unless(in_array('reports.view', $scope['permissions'], true), 403);
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $from);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $to);
        abort_unless($start <= $end && $start->diffInDays($end) <= 366 && $to <= $this->closing->businessDate(), 422);
        [$query, $dateField, $columns, $project] = match ($kind) {
            'sales' => [
                Sale::query()->where('stock_location_id', $location)->where('status', 'completed')->where('currency', 'AFN'),
                'business_date', ['number', 'date', 'total', 'discount', 'paid', 'current_due', 'payment_status'],
                fn (Sale $row) => [$row->sale_number, $row->business_date->toDateString(), $row->grand_total, $row->discount_total, $row->paid_total, $row->due_total, $row->payment_status],
            ],
            'returns' => [
                SaleReturn::query()->where('stock_location_id', $location)->where('status', 'completed')
                    ->whereHas('sale', fn ($q) => $q->where('stock_location_id', $location)->where('currency', 'AFN')),
                'business_date', ['number', 'date', 'refund_total', 'reason'],
                fn (SaleReturn $row) => [$row->return_number, $row->business_date->toDateString(), $row->refund_total, $row->reason ?? ''],
            ],
            'purchases' => [
                PurchaseInvoice::query()->where('currency', 'AFN')
                    ->whereHas('goodsReceipt', fn ($q) => $q->where('stock_location_id', $location))->with('supplier:id,name'),
                'invoice_date', ['number', 'date', 'supplier', 'total', 'paid', 'current_due', 'status'],
                fn (PurchaseInvoice $row) => [$row->invoice_number, $row->invoice_date->toDateString(), $row->supplier?->name ?? '', $row->grand_total, $row->paid_total, $row->balance_due, $row->status],
            ],
            'movements' => [
                StockMovement::query()->where('stock_location_id', $location)->where('branch_id', $branch)
                    ->with(['medicine:id,brand_name', 'batch:id,batch_number']),
                'occurred_at', ['occurred_at', 'medicine', 'batch', 'type', 'quantity', 'balance_after'],
                fn (StockMovement $row) => [$row->occurred_at->toDateTimeString(), $row->medicine?->brand_name ?? '', $row->batch?->batch_number ?? '', $row->movement_type, $row->quantity_delta, $row->balance_after],
            ],
        };
        $records = $query->whereDate($dateField, '>=', $from)->whereDate($dateField, '<=', $to)
            ->when($after !== null, fn ($q) => $q->where('id', '>', $after))->orderBy('id')->limit(51)->get();
        $page = $records->take(50);

        return [
            ...$this->identity($scope, $branch, $location),
            'kind' => $kind, 'from' => $from, 'to' => $to, 'currency' => 'AFN',
            'columns' => $columns,
            'rows' => $page->map(fn ($row) => ['id' => $row->id, 'values' => array_map(fn ($value) => (string) $value, $project($row))])->values()->all(),
            'next_cursor' => $records->count() > 50 ? $page->last()->id : null,
        ];
    }

    public function historicalFinance(MobileAccessContext $session, string $branch, string $location, string $revision, string $from, string $to): array
    {
        $scope = $this->scope($session, $branch, $location, $revision);
        abort_unless(in_array('reports.view', $scope['permissions'], true), 403);
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $from);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $to);
        abort_unless($start <= $end && $start->diffInDays($end) <= 366 && $to <= $this->closing->businessDate(), 422);
        $report = app(BranchFinancialReport::class)->report($session->userId, $from, $to, $branch, [$location]);
        $row = collect($report['rows'])->sole();

        return [
            ...$this->identity($scope, $branch, $location),
            'from' => $from, 'to' => $to, 'currency' => 'AFN',
            'metrics' => collect(BranchFinancialReport::METRICS)->mapWithKeys(fn ($key) => [$key => $row[$key]])->all(),
            'unposted_sales' => $row['unposted_sales'], 'non_afn_lines' => $row['non_afn_lines'],
            'unvalued_transfer_lines' => $row['unvalued_transfer_lines'],
            'stock_and_receivables_basis' => 'current_snapshot',
            'cash_balance_basis' => 'through_period_end',
        ];
    }

    public function financeWorkspace(MobileAccessContext $session, string $branch, string $location, string $revision): array
    {
        $scope = $this->scope($session, $branch, $location, $revision);
        $permissions = $scope['permissions'];
        $accounting = in_array('accounting.manage', $permissions, true);
        $perform = in_array('daily_closing.perform', $permissions, true);
        $approve = in_array('daily_closing.approve', $permissions, true);
        $reports = in_array('reports.view', $permissions, true);
        abort_unless($accounting || $perform || $approve || $reports, 403);
        $stock = StockLocation::query()->where('branch_id', $branch)->where('is_active', true)->findOrFail($location);
        $day = $this->closing->businessDate();
        $enabled = $this->closing->shiftsEnabled();
        $closing = ($perform || $approve) ? DailyClosing::query()->where('stock_location_id', $location)
            ->whereDate('business_date', $day)->first() : null;
        $shift = $perform ? CashierShift::query()->where('stock_location_id', $location)
            ->where('user_id', $session->userId)->whereDate('business_date', $day)->where('status', 'open')->first() : null;
        $expenses = $accounting ? Expense::query()->where('stock_location_id', $location)->where('currency', 'AFN')
            ->whereDate('business_date', $day)->orderByDesc('id')->limit(51)->get() : collect();
        $expenseAccounts = $accounting ? LedgerAccount::query()->where('is_active', true)->where('currency', 'AFN')
            ->where('type', 'expense')->orderBy('code')->limit(100)->get(['id', 'code', 'name']) : collect();
        $paymentAccounts = $accounting ? LedgerAccount::query()->where('is_active', true)->where('currency', 'AFN')
            ->where('type', 'asset')->whereIn('system_key', ['cash_on_hand', 'bank', 'mobile_money', 'hawala_clearing', 'other_clearing'])
            ->orderBy('code')->get(['id', 'code', 'name']) : collect();
        $blocked = $this->closing->salesBlocked($stock, $day);
        $shiftWrite = $perform && ConnectedWindowsWritePolicy::enabled('mobile.cashier.shift');
        $closingWrite = $approve && ConnectedWindowsWritePolicy::enabled('mobile.branch.closing.transition');

        return [
            ...$this->identity($scope, $branch, $location),
            'cashier_shifts_enabled' => $enabled,
            'can_post_expense' => $accounting && ! $blocked && ConnectedWindowsWritePolicy::enabled('connected.expense.post.v1'),
            'can_reverse_expense' => $accounting && ! $blocked && ConnectedWindowsWritePolicy::enabled('connected.expense.reverse.v1'),
            'can_open_shift' => $shiftWrite && $enabled && ! $blocked && $shift === null,
            'can_close_shift' => $shiftWrite && $shift !== null,
            'can_finalize' => $shiftWrite && $enabled && ! $blocked && $shift === null
                && ! CashierShift::query()->where('stock_location_id', $location)->whereDate('business_date', $day)->where('status', 'open')->exists(),
            'can_approve' => $closingWrite && $closing?->status === 'finalized',
            'can_reopen' => $closingWrite && in_array($closing?->status, ['finalized', 'approved'], true),
            'shift' => $shift?->only(['id', 'status', 'opening_cash']),
            'closing' => $closing?->only(['id', 'status', 'expected_cash', 'counted_cash', 'variance']),
            'summary' => ($perform || $approve || $reports || $accounting) ? $this->closing->snapshot($stock, $day) : null,
            'expense_accounts' => $expenseAccounts->values()->all(),
            'payment_accounts' => $paymentAccounts->values()->all(),
            'expenses_has_more' => $expenses->count() > 50,
            'expenses' => $expenses->take(50)->map(fn (Expense $expense) => $expense->only([
                'id', 'expense_number', 'amount', 'status', 'payee', 'expense_account_id', 'payment_account_id',
            ]))->values()->all(),
        ];
    }

    public function saleReturnSources(MobileAccessContext $session, string $branch, string $location, string $revision, string $number): array
    {
        $scope = $this->scope($session, $branch, $location, $revision);
        abort_unless(ConnectedWindowsWritePolicy::enabled('mobile.branch.sale.return')
            && in_array('returns.manage', $scope['permissions'], true), 403);
        $sale = Sale::query()->where('stock_location_id', $location)->where('status', 'completed')
            ->where('currency', 'AFN')->where('sale_number', $number)->firstOrFail();
        $lines = $sale->lines()->orderBy('id')->limit(101)->get();
        abort_if($lines->count() > 100, 422, 'Sale requires manual return review.');

        return [
            ...$this->identity($scope, $branch, $location),
            'sale_id' => $sale->id, 'sale_number' => $sale->sale_number, 'due' => $sale->due_total,
            'lines' => $lines->map(function ($line): array {
                $returned = (string) $line->returnLines()->whereHas('saleReturn', fn ($q) => $q->where('status', 'completed'))->sum('quantity');

                return [
                    'id' => $line->id, 'description' => $line->description, 'sold' => $line->quantity,
                    'remaining' => (string) BigDecimal::of($line->quantity)->minus($returned)->toScale(4),
                    'line_total' => $line->line_total,
                ];
            })->values()->all(),
        ];
    }

    public function saleReturnQuote(MobileAccessContext $session, string $branch, string $location, string $revision, string $saleId, array $lines): array
    {
        return DB::connection('tenant')->transaction(function () use ($session, $branch, $location, $revision, $saleId, $lines): array {
            $scope = $this->scope($session, $branch, $location, $revision);
            abort_unless(ConnectedWindowsWritePolicy::enabled('mobile.branch.sale.return')
                && in_array('returns.manage', $scope['permissions'], true), 403);
            $stock = StockLocation::query()->where('branch_id', $branch)->where('is_active', true)->lockForUpdate()->findOrFail($location);
            $sale = Sale::query()->where('stock_location_id', $location)->where('status', 'completed')
                ->where('currency', 'AFN')->lockForUpdate()->findOrFail($saleId);
            $quote = app(MobileBranchCommandService::class)->quoteSaleReturn($sale, $stock, $lines);

            return [
                ...$this->identity($scope, $branch, $location),
                'sale_id' => $sale->id, 'due' => $sale->due_total, ...$quote,
            ];
        });
    }

    public function transfers(MobileAccessContext $session, string $branch, string $location, string $revision): array
    {
        $scope = $this->scope($session, $branch, $location, $revision);
        abort_unless(array_intersect(BranchTransferService::PERMISSIONS, $scope['permissions']) !== [], 403);
        $canRequest = ConnectedWindowsWritePolicy::enabled('connected.branch.transfer.request.v1')
            && in_array('transfers.request', $scope['permissions'], true);
        $canTransition = ConnectedWindowsWritePolicy::enabled('connected.branch.transfer.transition.v1');
        $rows = BranchStockTransfer::query()
            ->where(fn ($q) => $q->where('source_location_id', $location)->orWhere('destination_location_id', $location))
            ->with(['lines.sourceBatch:id,batch_number,medicine_id', 'lines.sourceBatch.medicine:id,brand_name'])
            ->orderByDesc('change_sequence')->limit(51)->get();

        return [
            ...$this->identity($scope, $branch, $location),
            'can_request' => $canRequest,
            'destinations' => $canRequest ? collect($scope['locations'])->filter(fn ($row) => $row['branch_id'] !== $branch)->values()->all() : [],
            'has_more' => $rows->count() > 50,
            'items' => $rows->take(50)->map(function (BranchStockTransfer $transfer) use ($scope, $location, $canTransition): array {
                $source = $transfer->source_location_id === $location;
                $both = in_array($transfer->source_location_id, $scope['location_ids'], true)
                    && in_array($transfer->destination_location_id, $scope['location_ids'], true);
                $actions = [];
                if ($canTransition) {
                    if ($source && $both && in_array('transfers.approve', $scope['permissions'], true)) {
                        if ($transfer->status === 'requested') {
                            $actions[] = 'approve';
                        }
                        if (in_array($transfer->status, ['requested', 'approved'], true)) {
                            $actions[] = 'cancel';
                        }
                    }
                    if ($source && $transfer->status === 'approved' && in_array('transfers.dispatch', $scope['permissions'], true)) {
                        $actions[] = 'dispatch';
                    }
                    if (! $source && in_array($transfer->status, ['in_transit', 'partially_received'], true) && in_array('transfers.receive', $scope['permissions'], true)) {
                        $actions[] = 'receive';
                    }
                }

                return [
                    'id' => $transfer->id, 'status' => $transfer->status,
                    'source_location_id' => $transfer->source_location_id, 'destination_location_id' => $transfer->destination_location_id,
                    'actions' => $actions,
                    'lines' => $transfer->lines->map(fn ($line) => [
                        'id' => $line->id, 'batch_number' => $line->sourceBatch?->batch_number,
                        'medicine' => $line->sourceBatch?->medicine?->brand_name,
                        'quantity' => $line->quantity, 'received' => $line->received_quantity,
                    ])->values()->all(),
                ];
            })->values()->all(),
        ];
    }

    public function returnSources(MobileAccessContext $session, string $branch, string $location, string $revision, string $invoiceId): array
    {
        $scope = $this->scope($session, $branch, $location, $revision);
        abort_unless(array_diff(['inventory.adjust', 'purchases.manage', 'accounting.manage'], $scope['permissions']) === [], 403);
        $invoice = PurchaseInvoice::query()->whereKey($invoiceId)
            ->whereHas('purchaseOrder', fn ($query) => $query->where('stock_location_id', $location))
            ->whereHas('goodsReceipt', fn ($query) => $query->where('stock_location_id', $location))
            ->with(['goodsReceipt', 'purchaseOrder'])->firstOrFail();
        $receipt = $invoice->goodsReceipt;
        $order = $invoice->purchaseOrder;
        abort_unless($receipt->purchase_order_id === $order->id && $receipt->supplier_id === $invoice->supplier_id
            && $order->supplier_id === $invoice->supplier_id && $receipt->status === 'posted', 409);
        $lines = $receipt->lines()->with('medicine:id,brand_name')->orderBy('id')->limit(251)->get();
        abort_if($lines->count() > 250, 409);
        $keys = $lines->map(fn ($line) => "grn:{$receipt->id}:{$line->id}")->all();
        $movements = StockMovement::query()->whereIn('idempotency_key', $keys)->get()->keyBy('idempotency_key');
        $batches = ProductBatch::query()->where('branch_id', $branch)->where('stock_location_id', $location)
            ->where('supplier_id', $invoice->supplier_id)->whereIn('id', $movements->pluck('product_batch_id'))->get()->keyBy('id');
        $sources = [];
        foreach ($lines as $line) {
            $movement = $movements->get("grn:{$receipt->id}:{$line->id}");
            $batch = $movement === null ? null : $batches->get($movement->product_batch_id);
            if ($batch === null || $batch->medicine_id !== $line->medicine_id || $batch->status === 'recalled') {
                continue;
            }
            $sources[] = [
                'receipt_line_id' => $line->id, 'batch_id' => $batch->id, 'medicine' => $line->medicine?->brand_name ?? '',
                'batch_number' => $batch->batch_number, 'available' => $batch->available_quantity,
                'received' => $line->received_quantity,
            ];
        }

        return [
            ...$this->identity($scope, $branch, $location),
            'invoice_id' => $invoice->id, 'order_id' => $order->id, 'supplier_id' => $invoice->supplier_id,
            'sources' => $sources,
        ];
    }

    public function corrections(MobileAccessContext $session, string $branch, string $location, string $revision, ?string $invoiceId, ?string $draftId): array
    {
        abort_unless(ConnectedWindowsWritePolicy::enabled('purchase.correction.v1')
            && config('pharmacy.native_desktop_purchase_commands') === true
            && config('pharmacy.native_purchase_correction_v1') === true, 409);
        $scope = $this->scope($session, $branch, $location, $revision);
        abort_unless(array_diff(['inventory.adjust', 'purchases.manage', 'accounting.manage'], $scope['permissions']) === [], 403);
        $identity = $this->identity($scope, $branch, $location);
        $stockLocation = StockLocation::query()->where('branch_id', $branch)->where('is_active', true)->findOrFail($location);
        abort_if($this->closing->salesBlocked($stockLocation, $identity['business_date']), 409);
        if ($invoiceId !== null) {
            $invoice = PurchaseInvoice::query()->whereKey($invoiceId)->where('currency', 'AFN')
                ->whereHas('purchaseOrder', fn ($query) => $query->where('stock_location_id', $location))
                ->with('purchaseOrder')->firstOrFail();
            $order = $invoice->purchaseOrder;
            $receipts = $order->receipts()->orderBy('id')->limit(251)->get();
            abort_unless($order->status === 'received' && $invoice->status === 'open' && $order->currency === 'AFN'
                && $invoice->supplier_id === $order->supplier_id && BigDecimal::of($invoice->paid_total)->isZero()
                && BigDecimal::of($invoice->grand_total)->isEqualTo($order->grand_total)
                && $receipts->count() > 0 && $receipts->count() <= 250
                && $receipts->every(fn ($receipt) => $receipt->stock_location_id === $location
                    && $receipt->supplier_id === $invoice->supplier_id && $receipt->status === 'posted')
                && $receipts->contains('id', $invoice->goods_receipt_id), 409);

            return [...$identity, 'original' => [
                'invoice_id' => $invoice->id, 'order_id' => $order->id, 'supplier_id' => $invoice->supplier_id,
                'total' => $invoice->grand_total, 'receipt_ids' => $receipts->pluck('id')->all(),
            ]];
        }
        abort_unless(array_diff(['purchases.approve', 'inventory.manage'], $scope['permissions']) === [], 403);
        $drafts = PurchaseOrder::query()->where('stock_location_id', $location)->where('status', 'draft')
            ->where('currency', 'AFN')->where('number', 'like', 'PO-COR-%')
            ->whereDoesntHave('receipts')->whereDoesntHave('invoices');
        $validDraft = static fn (PurchaseOrder $order): bool => StockMovement::query()->where('stock_location_id', $location)
            ->where('movement_type', 'purchase_return')->where('metadata->replacement_order_id', $order->id)
            ->where('metadata->native_correction_key', strtolower(substr($order->number, 7)))->exists();
        if ($draftId === null) {
            $rows = $drafts->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get()->filter($validDraft);

            return [...$identity, 'drafts' => $rows->map(fn (PurchaseOrder $order) => [
                'id' => $order->id, 'number' => $order->number, 'total' => $order->grand_total,
            ])->values()->all()];
        }
        $order = $drafts->findOrFail($draftId);
        abort_unless($validDraft($order), 409);
        $lines = $order->lines()->orderBy('id')->limit(251)->get();
        abort_unless($lines->count() > 0 && $lines->count() <= 250
            && $lines->every(fn ($line) => BigDecimal::of($line->received_quantity)->isZero()), 409);

        return [...$identity, 'draft' => [
            'id' => $order->id, 'number' => $order->number, 'total' => $order->grand_total,
            'lines' => $lines->map(fn ($line) => $line->only(['id', 'medicine_id', 'description', 'ordered_quantity',
                'unit_cost', 'discount_amount', 'landed_cost_allocated']))->all(),
        ]];
    }

    public function correctionMedicines(MobileAccessContext $session, string $branch, string $location, string $revision, string $draft, string $search): array
    {
        // The same protected correction-draft review is required before exposing choices.
        $current = $this->corrections($session, $branch, $location, $revision, null, $draft);
        $query = Medicine::query()->where('is_active', true)
            ->where(fn ($query) => $query->where('barcode', $search)
                ->orWhere('medicine_code', 'like', '%'.$search.'%')
                ->orWhere('brand_name', 'like', '%'.$search.'%')
                ->orWhere('generic_name', 'like', '%'.$search.'%'))
            ->orderBy('brand_name')->orderBy('id')->limit(51)->get(['id', 'medicine_code', 'brand_name', 'strength']);

        unset($current['draft']);

        return [...$current, 'draft_id' => $draft, 'has_more' => $query->count() > 50,
            'medicines' => $query->take(50)->map(fn (Medicine $medicine) => [
                'id' => $medicine->id, 'code' => $medicine->medicine_code,
                'name' => $medicine->brand_name, 'strength' => $medicine->strength,
            ])->values()->all()];
    }

    public function settlementChoices(MobileAccessContext $session, string $branch, string $location, string $revision, string $kind, string $search): array
    {
        $scope = $this->scope($session, $branch, $location, $revision);
        $supplier = $kind === 'supplier';
        $permissions = $supplier ? ['purchases.manage', 'purchases.pay'] : ['customers.manage', 'pos.sell'];
        abort_unless(ConnectedWindowsWritePolicy::enabled($supplier ? 'mobile.supplier.payment' : 'mobile.customer.payment')
            && array_diff($permissions, $scope['permissions']) === [], 403);
        abort_unless(trim($search) !== '', 422);
        if ($supplier) {
            $rows = PurchaseInvoice::query()->where('currency', 'AFN')->whereIn('status', ['open', 'partially_paid'])
                ->where('balance_due', '>', 0)
                ->whereHas('goodsReceipt', fn ($query) => $query->where('stock_location_id', $location)->where('status', 'posted'))
                ->whereHas('purchaseOrder', fn ($query) => $query->where('stock_location_id', $location))
                ->where(fn ($query) => $query->where('invoice_number', 'like', '%'.$search.'%')
                    ->orWhereHas('supplier', fn ($query) => $query->where('name', 'like', '%'.$search.'%')))
                ->with('supplier:id,name')->orderByDesc('invoice_date')->orderByDesc('id')->limit(51)->get();
        } else {
            $rows = Sale::query()->where('stock_location_id', $location)->where('status', 'completed')->where('currency', 'AFN')
                ->whereNotNull('customer_id')->where('due_total', '>', 0)
                ->where(fn ($query) => $query->where('sale_number', 'like', '%'.$search.'%')
                    ->orWhereHas('customer', fn ($query) => $query->where('name', 'like', '%'.$search.'%')))
                ->with('customer:id,name')->orderByDesc('completed_at')->orderByDesc('id')->limit(51)->get();
        }

        return [...$this->identity($scope, $branch, $location), 'kind' => $kind, 'has_more' => $rows->count() > 50,
            'items' => $rows->take(50)->map(fn ($row) => [
                'id' => $row->id, 'number' => $supplier ? $row->invoice_number : $row->sale_number,
                'party_id' => $supplier ? $row->supplier_id : $row->customer_id,
                'party_name' => $supplier ? $row->supplier?->name : $row->customer?->name,
                'due' => $supplier ? $row->balance_due : $row->due_total,
            ])->values()->all()];
    }

    public function purchaseChoices(MobileAccessContext $session, string $branch, string $location, string $revision, string $kind, string $search): array
    {
        $scope = $this->scope($session, $branch, $location, $revision);
        abort_unless(ConnectedWindowsWritePolicy::enabled('connected.purchase.receive.v1')
            && array_diff(['purchases.manage', 'purchases.approve', 'inventory.manage', 'accounting.manage'], $scope['permissions']) === [], 403);
        abort_unless(trim($search) !== '', 422);
        if ($kind === 'supplier') {
            $rows = Supplier::query()->where('is_active', true)
                ->where(fn ($query) => $query->where('name', 'like', '%'.$search.'%')->orWhere('code', $search))
                ->orderBy('name')->orderBy('id')->limit(51)->get(['id', 'name', 'code']);
        } else {
            $rows = Medicine::query()->where('is_active', true)
                ->where(fn ($query) => $query->where('brand_name', 'like', '%'.$search.'%')->orWhere('medicine_code', $search)->orWhere('barcode', $search))
                ->orderBy('brand_name')->orderBy('id')->limit(51)->get(['id', 'brand_name', 'medicine_code', 'purchase_unit', 'expiry_tracking_required']);
        }

        return [...$this->identity($scope, $branch, $location), 'kind' => $kind,
            'has_more' => $rows->count() > 50,
            'items' => $rows->take(50)->map(fn ($row) => [
                'id' => $row->id, 'name' => $kind === 'supplier' ? $row->name : $row->brand_name,
                'code' => $kind === 'supplier' ? $row->code : $row->medicine_code,
                'unit' => $kind === 'supplier' ? null : $row->purchase_unit,
                'expiry_required' => $kind === 'medicine' && $row->expiry_tracking_required,
            ])->values()->all()];
    }

    public function previewReturn(MobileAccessContext $session, string $branch, string $revision, array $input): array
    {
        abort_unless(ConnectedWindowsWritePolicy::enabled('purchase.return.v1')
            && config('pharmacy.native_desktop_purchase_commands') === true
            && config('pharmacy.native_purchase_return_v1') === true, 409);
        $scope = $this->scope($session, $branch, $input['location_id'], $revision);
        $preview = $this->returns->preview($session, [
            ...$input, 'actor_id' => (string) $session->userId,
            'scope_revision' => $revision, 'business_date' => $this->closing->businessDate(),
        ]);

        return [
            ...$this->identity($scope, $branch, $input['location_id']),
            'preview' => $preview,
        ];
    }
}
