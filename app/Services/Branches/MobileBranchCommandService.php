<?php

namespace App\Services\Branches;

use App\Models\BranchStockTransfer;
use App\Models\CustomerSettlement;
use App\Models\DailyClosing;
use App\Models\Expense;
use App\Models\GoodsReceipt;
use App\Models\LedgerAccount;
use App\Models\Medicine;
use App\Models\PharmacySetting;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\SaleReturnRefund;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Services\Accounting\ExpenseService;
use App\Services\Accounting\OperationalAccountingService;
use App\Services\DailyClosing\DailyClosingService;
use App\Services\Inventory\InventoryAdjustmentService;
use App\Services\Inventory\PostGoodsReceiptToInventory;
use App\Services\Mobile\MobileGoodsReceiptService;
use App\Services\Mobile\MobilePaymentReversalService;
use App\Services\Mobile\OnlineMobileCommandPolicy;
use App\Services\Purchasing\PurchaseTotalsCalculator;
use App\Services\Sales\SaleReturnService;
use App\Services\Settings\PharmacySettings;
use App\Services\Sync\SyncAccessContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class MobileBranchCommandService
{
    public const TYPES = [
        'purchase.correction.complete.v1',
        'mobile.branch.purchase.create',
        'mobile.branch.purchase.transition',
        'mobile.branch.purchase.invoice',
        'mobile.branch.receipt.capture',
        'mobile.branch.receipt.post',
        'mobile.branch.inventory.adjust',
        'mobile.branch.sale.return',
        'mobile.branch.closing.transition',
        'mobile.branch.payment.reverse',
    ];

    public function __construct(
        private readonly PurchaseTotalsCalculator $totals,
        private readonly MobileGoodsReceiptService $receipts,
        private readonly PostGoodsReceiptToInventory $poster,
        private readonly InventoryAdjustmentService $adjustments,
        private readonly SaleReturnService $returns,
        private readonly DailyClosingService $closing,
    ) {}

    public function execute(SyncAccessContext $session, array $scope, array $event, bool $connectedWindows = false, bool $onlineMobile = false): array
    {
        $key = $event['idempotency_key'];
        try {
            // This savepoint rolls back reservation, stock, journals and result
            // together even if a caller handles a rejected acknowledgement.
            return DB::connection('tenant')->transaction(function () use ($session, $scope, $event, $key, $connectedWindows, $onlineMobile): array {
                $type = $event['event_type'];
                $payload = $event['payload'];
                $live = $connectedWindows || $onlineMobile;
                abort_if(! $onlineMobile && array_key_exists('online_mobile_activation', $payload), 403);
                if ($onlineMobile) {
                    abort_unless(! $connectedWindows && OnlineMobileCommandPolicy::enabled($type)
                        && ($payload['scope_revision'] ?? null) === $scope['revision'], 403);
                }
                $identity = Validator::make($payload, [
                    'idempotency_key' => ['required', 'uuid', Rule::in([$key])],
                    'actor_id' => ['required', 'string', Rule::in([(string) $session->userId])],
                    'stock_location_id' => ['required', 'ulid', Rule::in($scope['location_ids'])],
                ])->validate();
                $location = StockLocation::query()->where('is_active', true)
                    ->whereIn('branch_id', $scope['branch_ids'])->lockForUpdate()->findOrFail($identity['stock_location_id']);
                $permission = match ($type) {
                    'mobile.branch.purchase.create', 'mobile.branch.receipt.capture', 'purchase.correction.complete.v1', 'connected.purchase.receive.v1' => 'purchases.manage',
                    'mobile.branch.purchase.transition' => ($payload['operation'] ?? null) === 'approve' ? 'purchases.approve' : 'purchases.manage',
                    'mobile.branch.receipt.post' => 'inventory.manage',
                    'mobile.branch.purchase.invoice' => 'purchases.manage',
                    'mobile.branch.inventory.adjust' => 'inventory.adjust',
                    'mobile.branch.sale.return' => 'returns.manage',
                    'connected.branch.transfer.request.v1' => 'transfers.request',
                    'connected.branch.transfer.transition.v1' => match ($payload['operation'] ?? null) {
                        'approve', 'cancel' => 'transfers.approve',
                        'dispatch' => 'transfers.dispatch',
                        'receive' => 'transfers.receive',
                        default => null,
                    },
                    'mobile.branch.closing.transition' => 'daily_closing.approve',
                    'mobile.branch.payment.reverse', 'connected.expense.post.v1', 'connected.expense.reverse.v1' => 'accounting.manage',
                    'connected.settings.profile.v1' => 'settings.manage',
                    default => null,
                };
                abort_unless($permission !== null && in_array($permission, $scope['permissions'], true), 403);
                if ($type === 'purchase.correction.complete.v1') {
                    abort_unless(config('pharmacy.native_purchase_correction_v1') === true
                        && ($payload['scope_revision'] ?? null) === $scope['revision']
                        && array_diff(['purchases.manage', 'purchases.approve', 'inventory.manage', 'inventory.adjust', 'accounting.manage'], $scope['permissions']) === [], 403);
                }
                if ($type === 'connected.purchase.receive.v1') {
                    abort_unless(($onlineMobile ? OnlineMobileCommandPolicy::enabled($type) : ConnectedWindowsWritePolicy::enabled($type))
                        && ($payload['scope_revision'] ?? null) === $scope['revision']
                        && array_diff(['purchases.manage', 'purchases.approve', 'inventory.manage', 'accounting.manage'], $scope['permissions']) === [], 403);
                }
                if ($live && in_array($type, ['mobile.branch.sale.return', 'connected.branch.transfer.request.v1', 'connected.branch.transfer.transition.v1', 'mobile.branch.closing.transition', 'connected.expense.post.v1', 'connected.expense.reverse.v1', 'connected.settings.profile.v1'], true)) {
                    abort_unless(($onlineMobile ? OnlineMobileCommandPolicy::enabled($type) : ConnectedWindowsWritePolicy::enabled($type))
                        && ($payload['scope_revision'] ?? null) === $scope['revision'], 403);
                }
                if (in_array($type, ['connected.expense.post.v1', 'connected.expense.reverse.v1'], true)) {
                    abort_unless($live, 403);
                }
                if ($type === 'connected.settings.profile.v1') {
                    abort_unless($connectedWindows && $scope['mode'] === 'all', 403);
                }
                if ($type === 'connected.branch.transfer.request.v1') {
                    abort_unless($live && in_array($payload['destination_location_id'] ?? null, $scope['location_ids'], true), 403);
                }
                if ($type === 'connected.branch.transfer.transition.v1') {
                    abort_unless($live, 403);
                    $transferInput = Validator::make($payload, [
                        'transfer_id' => ['required', 'ulid'],
                        'operation' => ['required', Rule::in(['approve', 'dispatch', 'receive', 'cancel'])],
                        'lines' => ['required_if:operation,receive', 'array', 'max:100'],
                    ])->validate();
                    $transfer = BranchStockTransfer::query()->lockForUpdate()->findOrFail($transferInput['transfer_id']);
                    $operation = $transferInput['operation'];
                    $endpoint = $operation === 'receive' ? $transfer->destination_location_id : $transfer->source_location_id;
                    abort_unless($endpoint === $location->id, 403);
                    if (in_array($operation, ['approve', 'cancel'], true)) {
                        abort_unless(in_array($transfer->destination_location_id, $scope['location_ids'], true), 403);
                    }
                    if ($operation !== 'receive') {
                        abort_unless(($transferInput['lines'] ?? []) === [], 403);
                    }
                }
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
                    'connected.purchase.receive.v1' => $this->receiveConnectedPurchase($payload, $location, $user, $key),
                    'purchase.correction.complete.v1' => $this->completeCorrectionDraft($payload, $location, $user, $key),
                    'mobile.branch.purchase.transition' => $this->transitionPurchase($payload, $location, $user),
                    'mobile.branch.receipt.capture' => $this->capture($payload, $location, $user, $key),
                    'mobile.branch.receipt.post' => $this->postReceipt($payload, $location, $user),
                    'mobile.branch.purchase.invoice' => $this->invoice($payload, $location, $user),
                    'mobile.branch.inventory.adjust' => $this->adjust($payload, $location, $user, $key),
                    'mobile.branch.sale.return' => $this->returnSale($payload, $location, $user, $key, $live),
                    'connected.branch.transfer.request.v1' => app(BranchTransferService::class)->request($user->id, [
                        'source_location_id' => $location->id,
                        'destination_location_id' => $payload['destination_location_id'],
                        'notes' => $payload['notes'] ?? null,
                        'lines' => $payload['lines'] ?? [],
                    ], $key)->id,
                    'connected.branch.transfer.transition.v1' => app(BranchTransferService::class)->transition(
                        $user->id, $transferInput['transfer_id'], $transferInput['operation'], $key, $transferInput['lines'] ?? [],
                    )->id,
                    'mobile.branch.closing.transition' => $this->closingTransition($payload, $location, $user, $live),
                    'mobile.branch.payment.reverse' => $this->reversePayment($session, $payload, $location),
                    'connected.expense.post.v1' => $this->postConnectedExpense($payload, $location, $user, $key),
                    'connected.expense.reverse.v1' => $this->reverseConnectedExpense($payload, $location, $user),
                    'connected.settings.profile.v1' => $this->updateConnectedProfile($session, $payload, $key),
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

    private function updateConnectedProfile(SyncAccessContext $session, array $payload, string $key): string
    {
        $rules = ['name' => ['required', 'string', 'max:160'], 'phone' => ['present', 'nullable', 'string', 'max:40'],
            'address' => ['present', 'nullable', 'string', 'max:500'], 'receipt_footer' => ['present', 'nullable', 'string', 'max:500']];
        $data = Validator::make($payload, [
            'expected' => ['required', 'array:name,phone,address,receipt_footer'],
            'profile' => ['required', 'array:name,phone,address,receipt_footer'],
            ...collect($rules)->mapWithKeys(fn ($rule, $field) => ['expected.'.$field => $rule, 'profile.'.$field => $rule])->all(),
        ])->validate();
        app(PharmacySettings::class)->record($session->tenant);
        $record = PharmacySetting::query()->lockForUpdate()->findOrFail(1);
        $current = ['name' => $record->display_name ?? $session->tenant->name, 'phone' => $record->phone,
            'address' => $record->address, 'receipt_footer' => $record->receipt_footer];
        foreach ($current as $field => $value) {
            abort_unless(($data['expected'][$field] ?? '') === ($value ?? ''), 409);
        }
        $record->update(['display_name' => $data['profile']['name'], 'phone' => $data['profile']['phone'],
            'address' => $data['profile']['address'], 'receipt_footer' => $data['profile']['receipt_footer']]);

        return $key;
    }

    private function postConnectedExpense(array $payload, StockLocation $location, User $user, string $key): string
    {
        $data = Validator::make($payload, [
            'expense_account_id' => ['required', 'ulid'],
            'payment_account_id' => ['required', 'ulid'],
            'business_date' => ['required', 'date_format:Y-m-d'],
            'currency' => ['required', Rule::in(['AFN'])],
            'amount' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
            'payee' => ['nullable', 'string', 'max:180'],
            'reference' => ['nullable', 'string', 'max:160'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ])->validate();
        if ($data['business_date'] !== $this->closing->businessDate() || $this->closing->salesBlocked($location, $data['business_date'])) {
            throw ValidationException::withMessages(['business_date' => 'Current open business date is required.']);
        }
        LedgerAccount::query()->where('is_active', true)->where('currency', 'AFN')
            ->where('type', 'expense')->lockForUpdate()->findOrFail($data['expense_account_id']);
        LedgerAccount::query()->where('is_active', true)->where('currency', 'AFN')
            ->where('type', 'asset')->whereIn('system_key', ['cash_on_hand', 'bank', 'mobile_money', 'hawala_clearing', 'other_clearing'])
            ->lockForUpdate()->findOrFail($data['payment_account_id']);
        abort_if(Expense::query()->where('idempotency_key', $key)->exists(), 409);

        return app(ExpenseService::class)->post([
            ...$data, 'stock_location_id' => $location->id, 'idempotency_key' => $key,
        ], $user->id)->id;
    }

    private function reverseConnectedExpense(array $payload, StockLocation $location, User $user): string
    {
        $data = Validator::make($payload, [
            'expense_id' => ['required', 'ulid'],
            'business_date' => ['required', 'date_format:Y-m-d'],
            'expected_amount' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
            'reason' => ['required', 'string', 'max:500'],
        ])->validate();
        $expense = Expense::query()->where('stock_location_id', $location->id)->where('currency', 'AFN')
            ->lockForUpdate()->findOrFail($data['expense_id']);
        if ($data['business_date'] !== $this->closing->businessDate()
            || $this->closing->salesBlocked($location, $data['business_date'])
            || $expense->status !== 'posted'
            || BigDecimal::of($expense->amount)->isEqualTo($data['expected_amount']) === false) {
            throw ValidationException::withMessages(['expense_id' => 'Expense or business day changed. Review before reversing.']);
        }

        return app(ExpenseService::class)->reverse($expense, $data['reason'], $user->id, $data['business_date'])->id;
    }

    private function closingTransition(array $payload, StockLocation $location, User $user, bool $connectedWindows = false): string
    {
        $data = Validator::make($payload, [
            'closing_id' => ['required', 'ulid'], 'operation' => ['required', Rule::in(['approve', 'reopen'])],
            'reason' => ['required_if:operation,reopen', 'nullable', 'string', 'max:500'],
        ])->validate();
        $closing = DailyClosing::query()->where('stock_location_id', $location->id)->lockForUpdate()->findOrFail($data['closing_id']);
        if ($connectedWindows) {
            abort_unless(($payload['business_date'] ?? null) === $closing->business_date->toDateString()
                && ($payload['expected_status'] ?? null) === $closing->status, 409);
        }
        $result = $data['operation'] === 'approve' ? $this->closing->approve($closing, $user)
            : $this->closing->reopen($closing, $user, $data['reason']);

        return $result->id;
    }

    private function reversePayment(SyncAccessContext $session, array $payload, StockLocation $location): string
    {
        $data = Validator::make($payload, [
            'kind' => ['required', Rule::in(['customer', 'supplier'])], 'payment_id' => ['required', 'ulid'],
        ])->validate();
        if ($data['kind'] === 'customer') {
            CustomerSettlement::query()->whereHas('sale', fn ($q) => $q->where('stock_location_id', $location->id))
                ->lockForUpdate()->findOrFail($data['payment_id']);
        } else {
            SupplierPayment::query()->where('stock_location_id', $location->id)
                ->whereHas('invoice.goodsReceipt', fn ($q) => $q->where('stock_location_id', $location->id))
                ->lockForUpdate()->findOrFail($data['payment_id']);
        }

        return app(MobilePaymentReversalService::class)->reverse(
            $session, 'mobile-reversal:'.$data['kind'].':'.$data['payment_id'], $payload);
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
        } catch (InvalidArgumentException $exception) {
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

    /** Atomically edit and repost a linked native correction draft. The outer
     * command journal and savepoint bind the exact payload to its receipt. */
    private function completeCorrectionDraft(array $payload, StockLocation $location, User $user, string $key): string
    {
        $data = Validator::make($payload, [
            'purchase_order_id' => ['required', 'ulid'],
            'business_date' => ['required', 'date_format:Y-m-d'],
            'expected_total' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999'],
            'expected_lines' => ['required', 'array', 'min:1', 'max:250'],
            'expected_lines.*.id' => ['required', 'ulid', 'distinct:strict'],
            'expected_lines.*.medicine_id' => ['required', 'ulid'],
            'expected_lines.*.ordered_quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999'],
            'expected_lines.*.unit_cost' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999'],
            'expected_lines.*.discount_amount' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999'],
            'expected_lines.*.landed_cost_allocated' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999'],
            'lines' => ['required', 'array', 'min:1', 'max:250'],
            'lines.*.medicine_id' => ['required', 'ulid', 'distinct:strict'],
            'lines.*.ordered_quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999'],
            'lines.*.unit_cost' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999'],
            'lines.*.discount_amount' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999'],
            'lines.*.landed_cost_allocated' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999'],
            'lines.*.batch_number' => ['nullable', 'string', 'max:120'],
            'lines.*.manufactured_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:business_date'],
            'lines.*.expires_at' => ['nullable', 'date_format:Y-m-d'],
            'lines.*.sale_price' => ['nullable', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999'],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:business_date'],
        ])->validate();
        $order = $this->order($payload, $location);
        abort_unless($order->status === 'draft' && $order->currency === 'AFN'
            && str_starts_with($order->number, 'PO-COR-')
            && ! $order->receipts()->exists() && ! $order->invoices()->exists()
            && StockMovement::query()->where('stock_location_id', $location->id)
                ->where('movement_type', 'purchase_return')
                ->where('metadata->replacement_order_id', $order->id)
                ->where('metadata->native_correction_key', strtolower(substr($order->number, 7)))->exists(), 409);
        abort_unless($data['business_date'] === $this->closing->businessDate()
            && ! $this->closing->salesBlocked($location, $data['business_date']), 409);

        $fields = ['ordered_quantity', 'unit_cost', 'discount_amount', 'landed_cost_allocated'];
        $normalize = static function (array $line) use ($fields): array {
            $result = ['id' => (string) $line['id'], 'medicine_id' => (string) $line['medicine_id']];
            foreach ($fields as $field) {
                $result[$field] = (string) BigDecimal::of((string) $line[$field])->toScale(4);
            }

            return $result;
        };
        $current = $order->lines()->lockForUpdate()->get();
        $actual = $current->map(fn ($line) => $normalize($line->only(['id', 'medicine_id', ...$fields])))
            ->sortBy('id', SORT_STRING)->values()->all();
        $expected = collect($data['expected_lines'])->map($normalize)->sortBy('id', SORT_STRING)->values()->all();
        abort_unless($actual === $expected && BigDecimal::of($order->grand_total)->isEqualTo($data['expected_total'])
            && $current->every(fn ($line) => BigDecimal::of($line->received_quantity)->isZero()), 409);

        Supplier::query()->where('is_active', true)->lockForUpdate()->findOrFail($order->supplier_id);
        $medicines = Medicine::query()->where('is_active', true)->whereIn('id', collect($data['lines'])->pluck('medicine_id'))
            ->get()->keyBy('id');
        abort_unless($medicines->count() === count($data['lines']), 409);
        try {
            $totals = $this->totals->calculate($data['lines']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['lines' => $exception->getMessage()]);
        }
        if (BigDecimal::of($totals['grand_total'])->isPositive() === false
            || BigDecimal::of($totals['grand_total'])->isGreaterThan('999999999999')) {
            throw ValidationException::withMessages(['lines' => 'Corrected purchase total is outside the supported range.']);
        }

        $order->lines()->delete();
        $receiptLines = [];
        foreach ($data['lines'] as $line) {
            $medicine = $medicines->get($line['medicine_id']);
            if (! empty($line['manufactured_at']) && ! empty($line['expires_at']) && $line['expires_at'] < $line['manufactured_at']) {
                throw ValidationException::withMessages(['lines' => 'Expiry cannot precede manufacture.']);
            }
            $created = $order->lines()->create([
                'medicine_id' => $medicine->id,
                'description' => trim($medicine->brand_name.' '.($medicine->strength ?? '')),
                'ordered_quantity' => $line['ordered_quantity'], 'received_quantity' => '0.0000',
                'unit_cost' => $line['unit_cost'], 'discount_amount' => $line['discount_amount'],
                'landed_cost_allocated' => $line['landed_cost_allocated'], 'line_total' => $this->totals->lineTotal($line),
            ]);
            $receiptLines[] = [
                'purchase_order_line_id' => $created->id, 'received_quantity' => $line['ordered_quantity'],
                'bonus_quantity' => '0.0000', 'unit_cost' => $line['unit_cost'], 'sale_price' => $line['sale_price'] ?? null,
                'batch_number' => $line['batch_number'] ?? null, 'manufactured_at' => $line['manufactured_at'] ?? null,
                'expires_at' => $line['expires_at'] ?? null,
            ];
        }
        $order->update([...$totals, 'status' => 'approved', 'submitted_at' => now(),
            'approved_at' => now(), 'approved_by' => $user->id]);
        $receiptId = $this->capture([
            'purchase_order_id' => $order->id, 'stock_location_id' => $location->id,
            'received_at' => now()->toIso8601String(), 'lines' => $receiptLines,
        ], $location, $user, $key);
        $this->postReceipt(['goods_receipt_id' => $receiptId], $location, $user);

        return $this->invoice([
            'purchase_order_id' => $order->id, 'goods_receipt_id' => $receiptId,
            'invoice_date' => $data['business_date'], 'due_date' => $data['due_date'],
        ], $location, $user);
    }

    private function receiveConnectedPurchase(array $payload, StockLocation $location, User $user, string $key): string
    {
        $data = Validator::make($payload, [
            'business_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:business_date'],
            'expected_total' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.medicine_id' => ['required', 'ulid', 'distinct:strict'],
            'lines.*.batch_number' => ['nullable', 'string', 'max:120'],
            'lines.*.manufactured_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:business_date'],
            'lines.*.expires_at' => ['nullable', 'date_format:Y-m-d'],
            'lines.*.sale_price' => ['nullable', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999'],
        ])->validate();
        abort_unless($data['business_date'] === $this->closing->businessDate()
            && ! $this->closing->salesBlocked($location, $data['business_date']), 409);
        $orderId = $this->createPurchase([...$payload, 'order_date' => $data['business_date'], 'currency' => 'AFN'], $location, $user);
        $order = $this->order(['purchase_order_id' => $orderId], $location);
        abort_unless(BigDecimal::of($order->grand_total)->isEqualTo($data['expected_total']), 409);
        $byMedicine = collect($data['lines'])->keyBy('medicine_id');
        $receiptLines = [];
        foreach ($order->lines()->get() as $line) {
            $details = $byMedicine->get($line->medicine_id);
            if (! empty($details['manufactured_at']) && ! empty($details['expires_at']) && $details['expires_at'] < $details['manufactured_at']) {
                throw ValidationException::withMessages(['lines' => 'Expiry cannot precede manufacture.']);
            }
            $receiptLines[] = [
                'purchase_order_line_id' => $line->id, 'received_quantity' => $line->ordered_quantity,
                'bonus_quantity' => '0', 'unit_cost' => $line->unit_cost, 'sale_price' => $details['sale_price'] ?? null,
                'batch_number' => $details['batch_number'] ?? null, 'manufactured_at' => $details['manufactured_at'] ?? null,
                'expires_at' => $details['expires_at'] ?? null,
            ];
        }
        $order->update(['status' => 'approved', 'submitted_at' => now(), 'approved_at' => now(), 'approved_by' => $user->id]);
        $receiptId = $this->capture([
            'purchase_order_id' => $orderId, 'stock_location_id' => $location->id,
            'received_at' => now()->toIso8601String(), 'lines' => $receiptLines,
        ], $location, $user, $key);
        $this->postReceipt(['goods_receipt_id' => $receiptId], $location, $user);

        return $this->invoice([
            'purchase_order_id' => $orderId, 'goods_receipt_id' => $receiptId,
            'invoice_date' => $data['business_date'], 'due_date' => $data['due_date'],
            'supplier_invoice_number' => $payload['supplier_invoice_number'] ?? null,
        ], $location, $user);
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

    private function invoice(array $payload, StockLocation $location, User $user): string
    {
        $data = Validator::make($payload, [
            'goods_receipt_id' => ['required', 'ulid'],
            'invoice_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:invoice_date'],
            'supplier_invoice_number' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ])->validate();
        $order = $this->order($payload, $location);
        GoodsReceipt::query()->where('stock_location_id', $location->id)
            ->where('purchase_order_id', $order->id)->where('supplier_id', $order->supplier_id)
            ->where('status', 'posted')->lockForUpdate()->findOrFail($data['goods_receipt_id']);
        // This contract invoices a completed order exactly once; partial
        // receipts cannot be used to assign an entire unreceived liability.
        if ($order->status !== 'received' || $order->invoices()->where('status', '!=', 'cancelled')->exists()) {
            throw ValidationException::withMessages(['purchase_order_id' => 'Complete receipt of the order before invoicing; an active invoice must not already exist.']);
        }
        if (! empty($data['supplier_invoice_number']) && PurchaseInvoice::query()
            ->where('supplier_id', $order->supplier_id)->where('supplier_invoice_number', $data['supplier_invoice_number'])->exists()) {
            throw ValidationException::withMessages(['supplier_invoice_number' => 'Supplier invoice is already recorded.']);
        }
        $invoice = PurchaseInvoice::query()->create([
            'supplier_id' => $order->supplier_id, 'purchase_order_id' => $order->id,
            'goods_receipt_id' => $data['goods_receipt_id'],
            'invoice_number' => 'PINV-'.Str::upper(Str::ulid()->toBase32()),
            'supplier_invoice_number' => $data['supplier_invoice_number'] ?? null,
            'invoice_date' => $data['invoice_date'], 'due_date' => $data['due_date'],
            'currency' => $order->currency, 'status' => 'open',
            'subtotal' => $order->subtotal, 'discount_total' => $order->discount_total,
            'landed_cost_total' => $order->landed_cost_total, 'grand_total' => $order->grand_total,
            'paid_total' => '0', 'balance_due' => $order->grand_total,
            'created_by' => $user->id, 'notes' => $data['notes'] ?? null,
        ]);
        app(OperationalAccountingService::class)->postPurchaseInvoice($invoice);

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
        if ($delta->isZero() || BigDecimal::of($batch->available_quantity)->isEqualTo($data['expected_quantity']) === false
            || BigDecimal::of($batch->available_quantity)->plus($delta)->isNegative()
            || ($delta->isPositive() && ($batch->isExpired() || ! in_array($batch->status, ['active', 'depleted'], true)))
            || $data['business_date'] !== $this->closing->businessDate()
            || $this->closing->salesBlocked($location, $data['business_date'])) {
            throw ValidationException::withMessages(['quantity_delta' => 'Stock or business date changed. Review before retrying.']);
        }
        abort_if(StockMovement::query()->where('idempotency_key', $key)->exists(), 409);

        return $this->adjustments->post($batch, (string) $delta, $data['reason_code'], $data['reason'], $user->id, $key)->id;
    }

    private function returnSale(array $payload, StockLocation $location, User $user, string $key, bool $connectedWindows = false): string
    {
        $data = Validator::make($payload, [
            'sale_id' => ['required', 'ulid'],
            'business_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.sale_line_id' => ['required', 'ulid', 'distinct:strict'],
            'lines.*.quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
            // Older mobile clients did not send expected_due; bind that
            // compatibility field to the locked sale balance below.
            'expected_due' => [$connectedWindows ? 'required' : 'sometimes', 'numeric', 'decimal:0,4', 'min:0'],
            'expected_return_total' => [$connectedWindows ? 'required' : 'sometimes', 'numeric', 'decimal:0,4', 'gt:0'],
            'refunds' => [$connectedWindows ? 'required' : 'sometimes', 'array', 'max:4'],
            'refunds.*.method' => ['required', Rule::in(['cash', 'bank', 'mobile', 'credit'])],
            'refunds.*.amount' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
            'refunds.*.reference' => ['nullable', 'string', 'max:160'],
        ])->validate();
        $sale = Sale::query()->where('stock_location_id', $location->id)->where('status', 'completed')
            ->lockForUpdate()->findOrFail($data['sale_id']);
        $data['expected_due'] ??= (string) $sale->due_total;
        if ($data['business_date'] !== $this->closing->businessDate() || $sale->currency !== 'AFN'
            || BigDecimal::of($sale->due_total)->isEqualTo($data['expected_due']) === false) {
            throw ValidationException::withMessages(['sale_id' => 'Sale balance or business date changed. Refresh before returning.']);
        }
        abort_if(SaleReturn::query()->where('idempotency_key', $key)->exists(), 409);
        $quote = $this->quoteSaleReturn($sale, $location, $data['lines']);
        $returnTotal = BigDecimal::of($quote['total']);
        $allocation = ['refunds' => $quote['refunds'], 'credit' => $quote['credit']];
        if ($connectedWindows) {
            $confirmed = collect($data['refunds'])->map(fn (array $refund) => [
                'method' => $refund['method'], 'amount' => (string) BigDecimal::of($refund['amount'])->toScale(4),
            ])->sortBy('method')->values()->all();
            $actual = collect($allocation['refunds'])->sortBy('method')->values()->all();
            if ($returnTotal->isEqualTo($data['expected_return_total']) === false || $confirmed !== $actual) {
                throw ValidationException::withMessages(['refunds' => 'Return value or settlement changed. Review the current refund before posting.']);
            }
        }
        $returned = $this->returns->process($sale, $user, [...$data, 'refunds' => $allocation['refunds'], 'idempotency_key' => $key]);
        $due = BigDecimal::of($sale->due_total)->minus($allocation['credit']);
        $sale->update(['due_total' => (string) $due, 'payment_status' => $due->isZero() ? 'paid' : 'partial']);

        return $returned->id;
    }

    /** Caller holds the current sale and location locks; never posts a mutation. */
    public function quoteSaleReturn(Sale $sale, StockLocation $location, array $requestedLines): array
    {
        abort_unless($sale->stock_location_id === $location->id && $sale->status === 'completed' && $sale->currency === 'AFN', 403);
        if ($this->closing->salesBlocked($location)) {
            throw ValidationException::withMessages(['sale' => 'Business day is finalized.']);
        }
        $data = ['lines' => $requestedLines];
        $lineIds = collect($data['lines'])->pluck('sale_line_id');
        $lines = $sale->lines()->whereIn('id', $lineIds)->lockForUpdate()->get();
        abort_unless($lines->count() === $lineIds->count(), 403);
        $returnTotal = BigDecimal::zero();
        foreach ($lines as $line) {
            $input = collect($data['lines'])->firstWhere('sale_line_id', $line->id);
            $alreadyReturned = (string) $line->returnLines()->whereHas('saleReturn', fn ($q) => $q->where('status', 'completed'))->sum('quantity');
            if (BigDecimal::of($input['quantity'])->isGreaterThan(BigDecimal::of($line->quantity)->minus($alreadyReturned))) {
                throw ValidationException::withMessages(['lines' => 'Return quantity exceeds remaining sold quantity.']);
            }
            $returnTotal = $returnTotal->plus(BigDecimal::of($line->line_total)
                ->dividedBy($line->quantity, 8, RoundingMode::HalfUp)
                ->multipliedBy($input['quantity'])->toScale(4, RoundingMode::HalfUp));
            foreach ($line->allocations()->lockForUpdate()->get() as $allocation) {
                ProductBatch::query()->where('stock_location_id', $location->id)
                    ->where('branch_id', $location->branch_id)->lockForUpdate()->findOrFail($allocation->product_batch_id);
            }
        }
        $refunded = SaleReturn::query()->where('sale_id', $sale->id)->where('status', 'completed')->sum('refund_total');
        if (BigDecimal::of($refunded)->plus($returnTotal)->isGreaterThan($sale->grand_total)) {
            throw ValidationException::withMessages(['refunds' => 'Refund exceeds original sale amount.']);
        }

        $available = ['cash' => BigDecimal::zero()->minus($sale->change_total), 'bank' => BigDecimal::zero(), 'mobile' => BigDecimal::zero()];
        foreach ($sale->payments()->lockForUpdate()->get() as $payment) {
            if (isset($available[$payment->method])) {
                $available[$payment->method] = $available[$payment->method]->plus($payment->amount);
            }
        }
        $settlements = CustomerSettlement::query()->where('sale_id', $sale->id)
            ->whereHas('paymentJournal', fn ($q) => $q->where('status', 'posted'))->lockForUpdate()->get();
        foreach ($settlements as $payment) {
            if (isset($available[$payment->method])) {
                $available[$payment->method] = $available[$payment->method]->plus($payment->amount);
            }
        }
        $prior = SaleReturnRefund::query()
            ->whereIn('sale_return_id', SaleReturn::query()->select('id')->where('sale_id', $sale->id)->where('status', 'completed'))
            ->lockForUpdate()->get();
        foreach ($prior as $refund) {
            if (isset($available[$refund->method])) {
                $available[$refund->method] = $available[$refund->method]->minus($refund->amount);
            }
        }
        $allocation = app(BranchRefundAllocator::class)->allocate((string) $returnTotal, (string) $sale->due_total, $available);

        return ['total' => (string) $returnTotal->toScale(4), 'refunds' => $allocation['refunds'], 'credit' => $allocation['credit']];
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
