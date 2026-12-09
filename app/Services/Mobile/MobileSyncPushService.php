<?php

namespace App\Services\Mobile;

use App\Models\Customer;
use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoice;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Inventory\InventoryAdjustmentService;
use App\Services\Purchasing\RecordSupplierPayment;
use App\Services\Sales\PosSaleService;
use App\Services\Sync\SyncAccessContext;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class MobileSyncPushService
{
    public function __construct(
        private readonly PosSaleService $sales,
        private readonly MobileGoodsReceiptService $goodsReceipts,
        private readonly InventoryAdjustmentService $inventoryAdjustments,
    ) {}

    public function push(
        SyncAccessContext $context,
        array $events,
        bool $strictBranchScope = false,
        bool $connectedCheckout = false,
    ): array {
        $results = [];

        foreach ($events as $event) {
            $results[] = $this->pushEvent($context, $event, $strictBranchScope, $connectedCheckout);
        }

        return $results;
    }

    public function pushAuthorizedEvent(SyncAccessContext $context, array $event): array
    {
        $result = $this->pushEvent($context, $event, false);
        if (($result['status'] ?? null) !== 'accepted') {
            throw new RejectedReleasedSyncEvent($result);
        }

        return $result;
    }

    private function withinTenant(SyncAccessContext $context, \Closure $operation): mixed
    {
        if (tenancy()->initialized && (string) tenancy()->tenant->id === (string) $context->tenant->id) {
            return $operation();
        }

        return $context->tenant->run($operation);
    }

    private function pushEvent(
        SyncAccessContext $context,
        array $event,
        bool $strictBranchScope,
        bool $connectedCheckout = false,
    ): array {
        $idempotencyKey = (string) ($event['idempotency_key'] ?? '');
        $eventType = (string) ($event['event_type'] ?? '');
        $payload = is_array($event['payload'] ?? null)
            ? $event['payload']
            : [];

        if (in_array($eventType, ['purchase.return.v1', 'purchase.correction.v1', 'purchase.correction.complete.v1'], true) && ! $strictBranchScope) {
            return $this->rejected($idempotencyKey, 'branch_protocol_required', 'Current branch authorization is required.', retryable: true);
        }

        if ($eventType === 'purchase.correction.complete.v1') {
            return $this->rejected($idempotencyKey, 'purchase_correction_completion_unavailable', 'Retain this correction until completion is supported.', retryable: true);
        }

        if ($eventType === 'purchase.correction.v1') {
            if (config('pharmacy.native_purchase_correction_v1') !== true) {
                return $this->rejected($idempotencyKey, 'purchase_correction_contract_disabled', 'Retain this correction until the server supports the versioned contract.', retryable: true);
            }

            try {
                $id = $this->withinTenant($context, fn () => app(NativePurchaseCorrectionService::class)->post($context, $idempotencyKey, $payload));

                return ['idempotency_key' => $idempotencyKey, 'status' => 'accepted', 'server_id' => $id];
            } catch (ValidationException $exception) {
                return $this->rejected($idempotencyKey, 'validation_failed', (string) collect($exception->errors())->flatten()->first());
            } catch (ModelNotFoundException) {
                return $this->rejected($idempotencyKey, 'reference_missing', 'Exact purchase references are unavailable.');
            } catch (HttpExceptionInterface $exception) {
                return $this->rejected($idempotencyKey, 'permission_or_identity', 'Purchase correction authority or identity could not be verified.');
            } catch (Throwable $exception) {
                report($exception);

                return $this->rejected($idempotencyKey, 'server_error', 'Check the server before retrying this correction.', retryable: true);
            }
        }

        if ($eventType === 'purchase.return.v1') {
            if (config('pharmacy.native_purchase_return_v1') !== true) {
                return $this->rejected($idempotencyKey, 'purchase_return_contract_disabled', 'Retain this return until the server supports the versioned purchasing contract.', retryable: true);
            }

            try {
                $id = $this->withinTenant($context, fn () => app(NativePurchaseReturnService::class)->post($context, $idempotencyKey, $payload));

                return ['idempotency_key' => $idempotencyKey, 'status' => 'accepted', 'server_id' => $id];
            } catch (ValidationException $exception) {
                return $this->rejected($idempotencyKey, 'validation_failed', (string) collect($exception->errors())->flatten()->first());
            } catch (ModelNotFoundException) {
                return $this->rejected($idempotencyKey, 'reference_missing', 'Exact purchase references are unavailable.');
            } catch (HttpExceptionInterface $exception) {
                return $this->rejected($idempotencyKey, 'permission_or_identity', 'Purchase return authority or identity could not be verified.');
            } catch (Throwable $exception) {
                report($exception);

                return $this->rejected($idempotencyKey, 'server_error', 'Check the server before retrying this return.', retryable: true);
            }
        }

        if ($eventType === 'mobile.supplier.credit_note') {
            try {
                $id = app(MobileSupplierReturnService::class)->post($context, $idempotencyKey, $payload);

                return ['idempotency_key' => $idempotencyKey, 'status' => 'accepted', 'server_id' => $id];
            } catch (ValidationException $exception) {
                return $this->rejected($idempotencyKey, 'validation_failed', (string) collect($exception->errors())->flatten()->first());
            } catch (ModelNotFoundException) {
                return $this->rejected($idempotencyKey, 'reference_missing', 'Exact invoice, batch or location unavailable.');
            } catch (HttpExceptionInterface) {
                return $this->rejected($idempotencyKey, 'permission_or_identity', 'Credit note permission or identity could not be verified.');
            } catch (Throwable $exception) {
                report($exception);

                return $this->rejected($idempotencyKey, 'server_error', 'Check the server before retrying this supplier credit note.', retryable: true);
            }
        }

        if ($eventType === 'mobile.stock.transfer') {
            try {
                $id = app(MobileStockTransferService::class)->transfer($context, $idempotencyKey, $payload);

                return ['idempotency_key' => $idempotencyKey, 'status' => 'accepted', 'server_id' => $id];
            } catch (ValidationException $exception) {
                return $this->rejected($idempotencyKey, 'validation_failed', (string) collect($exception->errors())->flatten()->first());
            } catch (ModelNotFoundException) {
                return $this->rejected($idempotencyKey, 'reference_missing', 'Batch or location is not available.');
            } catch (HttpExceptionInterface $exception) {
                return $this->rejected($idempotencyKey, 'permission_or_identity', 'Transfer permission or request identity could not be verified.');
            } catch (Throwable $exception) {
                report($exception);

                return $this->rejected($idempotencyKey, 'server_error', 'Check the server before retrying this transfer.', retryable: true);
            }
        }

        if ($eventType === 'mobile.cashier.shift') {
            try {
                $id = app(MobileCashierShiftService::class)->post($context, $idempotencyKey, $payload);

                return ['idempotency_key' => $idempotencyKey, 'status' => 'accepted', 'server_id' => $id];
            } catch (ValidationException $exception) {
                return $this->rejected($idempotencyKey, 'validation_failed', (string) collect($exception->errors())->flatten()->first());
            } catch (ModelNotFoundException) {
                return $this->rejected($idempotencyKey, 'reference_missing', 'Shift or location is not available.');
            } catch (HttpExceptionInterface) {
                return $this->rejected($idempotencyKey, 'permission_or_identity', 'Shift permission or request identity could not be verified.');
            } catch (Throwable $exception) {
                report($exception);

                return $this->rejected($idempotencyKey, 'server_error', 'Check the server before retrying this shift operation.', retryable: true);
            }
        }

        if ($eventType === 'mobile.payment.reverse') {
            try {
                $id = app(MobilePaymentReversalService::class)->reverse($context, $idempotencyKey, $payload);

                return ['idempotency_key' => $idempotencyKey, 'status' => 'accepted', 'server_id' => $id];
            } catch (ValidationException $exception) {
                return $this->rejected($idempotencyKey, 'validation_failed', (string) collect($exception->errors())->flatten()->first());
            } catch (ModelNotFoundException) {
                return $this->rejected($idempotencyKey, 'reference_missing', 'Payment or party no longer exists.');
            } catch (HttpExceptionInterface $exception) {
                return $this->rejected($idempotencyKey, 'permission_or_identity', 'Payment reversal permission or identity could not be verified.');
            } catch (Throwable $exception) {
                report($exception);

                return $this->rejected($idempotencyKey, 'server_error', 'Check the server before retrying this reversal.', retryable: true);
            }
        }

        if ($eventType === 'mobile.inventory.write_off') {
            try {
                $adjustment = app(MobileExpiredStockService::class)->writeOff($context, $idempotencyKey, $payload);

                return ['idempotency_key' => $idempotencyKey, 'status' => 'accepted', 'server_id' => (string) $adjustment->id];
            } catch (ValidationException $exception) {
                return $this->rejected($idempotencyKey, 'validation_failed', (string) collect($exception->errors())->flatten()->first());
            } catch (ModelNotFoundException) {
                return $this->rejected($idempotencyKey, 'reference_missing', 'The exact inventory batch does not exist.');
            } catch (HttpExceptionInterface) {
                return $this->rejected($idempotencyKey, 'request_conflict', 'Write-off permission or request identity could not be verified.');
            } catch (Throwable $exception) {
                report($exception);

                return $this->rejected($idempotencyKey, 'server_error', 'The server could not post this write-off.', retryable: true);
            }
        }

        if ($eventType === 'mobile.medicine.create') {
            try {
                $medicine = app(MobileMedicineCatalogService::class)->createFromRequest($context, $idempotencyKey, $payload);

                return ['idempotency_key' => $idempotencyKey, 'status' => 'accepted', 'server_id' => (string) $medicine->id];
            } catch (ValidationException $exception) {
                return $this->rejected($idempotencyKey, 'validation_failed', (string) collect($exception->errors())->flatten()->first());
            } catch (HttpExceptionInterface $exception) {
                return $this->rejected($idempotencyKey, 'request_conflict', 'Medicine request identity or permission could not be verified.');
            } catch (Throwable $exception) {
                report($exception);

                return $this->rejected($idempotencyKey, 'server_error', 'The server could not process this catalog request.', retryable: true);
            }
        }

        if (in_array($eventType, ['mobile.customer.payment', 'mobile.supplier.payment'], true)) {
            return $this->pushMobileInvoicePayment($context, $eventType === 'mobile.supplier.payment', $payload, $idempotencyKey);
        }

        if ($eventType === 'medicine.upsert') {
            return $this->pushMedicineUpsert(
                $context,
                $payload,
                $idempotencyKey,
            );
        }

        if ($eventType === 'purchase.invoice.created') {
            return $this->pushPurchaseInvoice($context, $payload, $idempotencyKey);
        }

        if ($eventType === 'goods.receipt.posted') {
            return $this->pushDesktopGoodsReceipt($context, $payload, $idempotencyKey);
        }

        if ($eventType === 'goods_receipt.create') {
            return $this->pushGoodsReceipt($context, $payload, $idempotencyKey);
        }

        if ($eventType === 'supplier.payment.recorded') {
            return $this->pushSupplierPayment($context, $payload, $idempotencyKey);
        }

        if ($eventType === 'inventory.adjusted') {
            return $this->pushInventoryAdjustment($context, $payload, $idempotencyKey);
        }

        if ($eventType === 'supplier.returned') {
            return $this->pushSupplierReturn($context, $payload, $idempotencyKey);
        }

        if ($eventType === 'customer.upsert') {
            return $this->pushCustomerUpsert(
                $context,
                $payload,
                $idempotencyKey,
            );
        }

        if (! in_array($eventType, ['sale.completed', 'sale.walk_in_adjusted.v1'], true)) {
            return $this->rejected(
                $idempotencyKey,
                'unsupported_event',
                'This synchronization event type is not supported.',
            );
        }

        if (($eventType === 'sale.walk_in_adjusted.v1') !== array_key_exists('walk_in_adjustment_v1', $payload)) {
            return $this->rejected($idempotencyKey, 'adjustment_contract_mismatch', 'The adjusted sale requires its versioned event type.');
        }

        if (($payload['idempotency_key'] ?? null) !== $idempotencyKey) {
            return $this->rejected(
                $idempotencyKey,
                'idempotency_mismatch',
                'The event and payload idempotency keys do not match.',
            );
        }

        if ((string) ($payload['cashier_user_id'] ?? '') !==
            (string) $context->userId) {
            return $this->rejected(
                $idempotencyKey,
                'cashier_mismatch',
                'The offline sale belongs to a different pharmacy user.',
            );
        }

        try {
            return $this->withinTenant($context, function () use (
                $context,
                $payload,
                $idempotencyKey,
                $strictBranchScope,
                $connectedCheckout,
            ): array {
                $user = User::query()
                    ->whereKey($context->userId)
                    ->where('is_active', true)
                    ->firstOrFail();

                $versioned = in_array($payload['checkout_protocol'] ?? null, ['connected_checkout_v1', 'connected_checkout_v2'], true);
                if ($versioned && (! $connectedCheckout || ! $strictBranchScope || array_key_exists('walk_in_adjustment_v1', $payload))) {
                    throw ValidationException::withMessages(['checkout_protocol' => 'Connected checkout is not authorized.']);
                }
                if ($versioned) {
                    unset($payload['customer_email'], $payload['customer_phone'], $payload['stock_location_code']);
                    if (is_array($payload['lines'] ?? null)) {
                        foreach ($payload['lines'] as &$line) {
                            if (is_array($line)) {
                                unset($line['medicine_code']);
                            }
                        }
                        unset($line);
                    }
                }
                $resolved = $this->resolveReferences($payload);

                $data = [
                    'stock_location_id' => $resolved['stock_location_id'],
                    'customer_id' => $resolved['customer_id'],
                    '_allow_inactive_references' => ! $strictBranchScope,
                    '_authenticated_sync' => true,
                    'business_date' => $payload['business_date'] ?? null,
                    '_strict_branch_scope' => $strictBranchScope,
                    'idempotency_key' => $idempotencyKey,
                    'notes' => 'Synced from an offline pharmacy client.',
                    'prescription_reference' => $payload['prescription_reference'] ?? null,
                    'prescriber_name' => $payload['prescriber_name'] ?? null,
                    'prescription_date' => $payload['prescription_date'] ?? null,
                    'lines' => $resolved['lines'],
                    'payments' => $payload['payments'] ?? [],
                ];

                Validator::make($data, [
                    'stock_location_id' => ['required', 'string'],
                    'customer_id' => ['nullable', 'string'],
                    'idempotency_key' => ['required', 'string', 'max:191'],
                    'business_date' => ['nullable', 'date_format:Y-m-d'],
                    'lines' => ['required', 'array', 'min:1', 'max:100'],
                    'lines.*.medicine_id' => ['required', 'string'],
                    'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
                    'lines.*.unit_price' => ['nullable', 'numeric', 'min:0'],
                    'lines.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
                    'payments' => ['required', 'array', 'min:1', 'max:10'],
                    'payments.*.method' => [
                        'required',
                        Rule::in(['cash', 'bank', 'mobile', 'credit']),
                    ],
                    'payments.*.amount' => ['required', 'numeric', 'gt:0'],
                    'payments.*.reference' => ['nullable', 'string', 'max:160'],
                ])->validate();

                // Never silently discard a versioned adjustment and accept it as a
                // normal sale with cash change. Both native clients share this route.
                if (array_key_exists('walk_in_adjustment_v1', $payload)) {
                    if (config('pharmacy.native_walk_in_adjustment_v1') !== true) {
                        throw ValidationException::withMessages(['walk_in_adjustment_v1' => 'The native adjustment rollout is disabled.']);
                    }
                    if ($data['customer_id'] !== null
                        || ! in_array('pos.sell', $context->permissions, true)
                        || ! in_array('pos.price_override', $context->permissions, true)) {
                        throw ValidationException::withMessages(['walk_in_adjustment_v1' => 'Walk-in adjustment permission is required.']);
                    }
                    $data['walk_in_adjustment_v1'] = $payload['walk_in_adjustment_v1'];
                    Validator::make($data, [
                        'walk_in_adjustment_v1' => ['required', 'array:original_total,target_total'],
                        'walk_in_adjustment_v1.original_total' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
                        'walk_in_adjustment_v1.target_total' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
                        'lines.*.quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:99999999'],
                        'lines.*.original_line_total' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999'],
                        'lines.*.adjusted_line_total' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999'],
                        'lines.*.discount_amount' => ['nullable', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999'],
                        'lines.*.override_price' => ['prohibited'],
                        'payments.*.method' => ['required', Rule::in(['cash'])],
                        'payments.*.amount' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
                    ])->validate();
                }

                if ($versioned) {
                    $data['expected_checkout_total'] = $payload['expected_checkout_total'] ?? null;
                    Validator::make($data, [
                        'expected_checkout_total' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
                        'lines' => ['required', 'array', 'min:1', 'max:50'],
                        'lines.*.quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:99999999'],
                        'lines.*.override_price' => ['prohibited'],
                        'lines.*.unit_price' => ['prohibited'],
                        'lines.*.discount_amount' => ['prohibited'],
                        'payments' => ['required', 'array', 'min:1', 'max:2'],
                        'payments.*.method' => ['required', 'distinct', Rule::in(['cash', 'credit'])],
                        'payments.*.amount' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
                    ])->validate();
                    $settled = BigDecimal::zero();
                    $credit = BigDecimal::zero();
                    foreach ($data['payments'] as $payment) {
                        $settled = $settled->plus((string) $payment['amount']);
                        if ($payment['method'] === 'credit') {
                            $credit = $credit->plus((string) $payment['amount']);
                        }
                    }
                    if (! $settled->isEqualTo((string) $data['expected_checkout_total'])
                        || (! $credit->isZero() && $data['customer_id'] === null)) {
                        throw ValidationException::withMessages(['payments' => 'Exact cash and credit amounts and a customer for credit are required.']);
                    }
                    $data['_connected_checkout'] = true;
                    $data['prescription_reviewed'] = $payload['prescription_reviewed'] ?? false;
                    $data['_expected_credit'] = (string) $credit;
                } elseif (array_key_exists('expected_checkout_total', $payload)) {
                    $data['expected_checkout_total'] = $payload['expected_checkout_total'];
                    Validator::make($data, [
                        'expected_checkout_total' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
                        'payments' => ['required', 'array', 'size:1'],
                        'payments.0.method' => ['required', Rule::in(['cash'])],
                        'payments.0.amount' => ['required', 'numeric', 'decimal:0,4', 'same:expected_checkout_total'],
                        'walk_in_adjustment_v1' => ['prohibited'],
                    ])->validate();
                }

                $sale = $this->sales->checkout($user, $data, requireWebPrescriptionReview: $connectedCheckout);

                return [
                    'idempotency_key' => $idempotencyKey,
                    'status' => 'accepted',
                    'aggregate_type' => 'sale',
                    'local_id' => $payload['local_id'] ?? null,
                    'server_id' => $sale->id,
                    'sale_number' => $sale->sale_number,
                    'server_updated_at' => $sale->updated_at?->toISOString(),
                ];
            });
        } catch (ValidationException $exception) {
            [$code, $message] = $this->validationConflict(
                $exception->errors(),
            );

            return $this->rejected(
                $idempotencyKey,
                $code,
                $message,
            );
        } catch (ModelNotFoundException $exception) {
            $model = class_basename($exception->getModel());
            $ids = implode(', ', array_map(
                static fn (mixed $id): string => (string) $id,
                $exception->getIds(),
            ));
            $reference = $ids !== '' ? " ({$ids})" : '';

            return $this->rejected(
                $idempotencyKey,
                'reference_missing',
                "{$model} reference{$reference} could not be resolved for this historical sale.",
            );
        } catch (Throwable $exception) {
            report($exception);

            return $this->rejected(
                $idempotencyKey,
                'server_error',
                'The server could not process this event.',
                retryable: true,
            );
        }
    }

    private function pushPurchaseInvoice(
        SyncAccessContext $context,
        array $payload,
        string $idempotencyKey,
    ): array {
        if (! in_array('purchases.manage', $context->permissions, true)) {
            return $this->rejected($idempotencyKey, 'permission_denied',
                'The signed-in pharmacy user cannot synchronize purchase invoices.');
        }

        if (($payload['idempotency_key'] ?? null) !== $idempotencyKey) {
            return $this->rejected($idempotencyKey, 'idempotency_mismatch',
                'The event and payload idempotency keys do not match.');
        }

        $validator = Validator::make($payload, [
            'local_id' => ['required', 'string', 'max:64'],
            'invoice_number' => ['required', 'string', 'max:80'],
            'supplier_code' => ['required', 'string', 'max:60'],
            'invoice_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date'],
            'currency' => ['required', 'string', 'size:3'],
            'subtotal' => ['required', 'numeric', 'min:0'],
            'discount_total' => ['required', 'numeric', 'min:0'],
            'landed_cost_total' => ['required', 'numeric', 'min:0'],
            'grand_total' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        if ($validator->fails()) {
            return $this->rejected($idempotencyKey, 'validation_failed',
                (string) collect($validator->errors()->all())->first());
        }

        try {
            return $this->withinTenant($context, function () use (
                $context, $payload, $idempotencyKey
            ): array {
                $existing = PurchaseInvoice::query()
                    ->where('invoice_number', trim((string) $payload['invoice_number']))
                    ->first();
                if ($existing !== null) {
                    return [
                        'idempotency_key' => $idempotencyKey,
                        'status' => 'accepted',
                        'aggregate_type' => 'purchase_invoice',
                        'local_id' => $payload['local_id'] ?? null,
                        'server_id' => $existing->id,
                        'invoice_number' => $existing->invoice_number,
                    ];
                }

                $supplier = Supplier::query()
                    ->where('code', trim((string) $payload['supplier_code']))
                    ->firstOrFail();

                $invoice = PurchaseInvoice::query()->create([
                    'supplier_id' => $supplier->id,
                    'invoice_number' => $payload['invoice_number'],
                    'invoice_date' => $payload['invoice_date'],
                    'due_date' => $payload['due_date'] ?? null,
                    'currency' => strtoupper((string) $payload['currency']),
                    'status' => 'open',
                    'subtotal' => $payload['subtotal'],
                    'discount_total' => $payload['discount_total'],
                    'landed_cost_total' => $payload['landed_cost_total'],
                    'grand_total' => $payload['grand_total'],
                    'paid_total' => 0,
                    'balance_due' => $payload['grand_total'],
                    'created_by' => (int) $context->userId,
                    'notes' => $payload['notes'] ?? null,
                ]);

                return [
                    'idempotency_key' => $idempotencyKey,
                    'status' => 'accepted',
                    'aggregate_type' => 'purchase_invoice',
                    'local_id' => $payload['local_id'] ?? null,
                    'server_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                ];
            });
        } catch (ValidationException $exception) {
            return $this->rejected($idempotencyKey, 'validation_failed',
                (string) collect($exception->errors())->flatten()->first());
        } catch (ModelNotFoundException $exception) {
            return $this->rejected($idempotencyKey, 'reference_missing',
                'The supplier could not be resolved.');
        } catch (Throwable $exception) {
            report($exception);

            return $this->rejected($idempotencyKey, 'server_error',
                'The server could not process this purchase invoice.', retryable: true);
        }
    }

    private function pushGoodsReceipt(
        SyncAccessContext $context,
        array $payload,
        string $idempotencyKey,
    ): array {
        if (! in_array('purchases.manage', $context->permissions, true)) {
            return $this->rejected($idempotencyKey, 'permission_denied', 'Purchasing permission is required.');
        }

        if ($idempotencyKey === '' || strlen($idempotencyKey) > 120 ||
            ($payload['idempotency_key'] ?? null) !== $idempotencyKey) {
            return $this->rejected($idempotencyKey, 'idempotency_mismatch', 'A matching idempotency key is required.');
        }

        try {
            return $this->withinTenant($context, function () use ($context, $payload, $idempotencyKey): array {
                $user = User::query()->whereKey($context->userId)->where('is_active', true)->firstOrFail();
                $receipt = $this->goodsReceipts->capture($user, $payload, $idempotencyKey);

                return [
                    'idempotency_key' => $idempotencyKey,
                    'status' => 'accepted',
                    'aggregate_type' => 'goods_receipt',
                    'local_id' => $payload['local_id'] ?? null,
                    'server_id' => $receipt->id,
                    'receipt_number' => $receipt->receipt_number,
                    'inventory_status' => $receipt->status,
                    'server_updated_at' => $receipt->updated_at?->toISOString(),
                ];
            });
        } catch (ValidationException $exception) {
            return $this->rejected($idempotencyKey, 'validation_failed',
                (string) (collect($exception->errors())->flatten()->first() ?? 'Invalid receipt.'));
        } catch (ModelNotFoundException $exception) {
            return $this->rejected($idempotencyKey, 'reference_missing', 'The user or purchase order no longer exists.');
        } catch (Throwable $exception) {
            report($exception);

            return $this->rejected($idempotencyKey, 'server_error', 'Could not capture receipt.', retryable: true);
        }
    }

    private function pushDesktopGoodsReceipt(
        SyncAccessContext $context,
        array $payload,
        string $idempotencyKey,
    ): array {
        if (! in_array('inventory.manage', $context->permissions, true)
            && ! in_array('purchases.manage', $context->permissions, true)) {
            return $this->rejected($idempotencyKey, 'permission_denied',
                'The signed-in pharmacy user cannot synchronize goods receipts.');
        }

        if (($payload['idempotency_key'] ?? null) !== $idempotencyKey) {
            return $this->rejected($idempotencyKey, 'idempotency_mismatch',
                'The event and payload idempotency keys do not match.');
        }

        $validator = Validator::make($payload, [
            'local_id' => ['required', 'string', 'max:64'],
            'receipt_number' => ['required', 'string', 'max:80'],
            'stock_location_code' => ['required', 'string', 'max:60'],
            'lines' => ['required', 'array', 'min:1', 'max:250'],
            'lines.*.medicine_code' => ['required', 'string', 'max:80'],
            'lines.*.batch_number' => ['nullable', 'string', 'max:120'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.purchase_cost' => ['required', 'numeric', 'min:0'],
            'lines.*.sale_price' => ['nullable', 'numeric', 'min:0'],
            'lines.*.expires_at' => ['nullable', 'date'],
        ]);
        if ($validator->fails()) {
            return $this->rejected($idempotencyKey, 'validation_failed',
                (string) collect($validator->errors()->all())->first());
        }

        try {
            return $this->withinTenant($context, function () use (
                $context, $payload, $idempotencyKey
            ): array {
                $location = StockLocation::query()
                    ->where('code', trim((string) $payload['stock_location_code']))
                    ->firstOrFail();

                foreach ($payload['lines'] as $index => $line) {
                    $medicine = Medicine::query()
                        ->where('medicine_code', trim((string) $line['medicine_code']))
                        ->firstOrFail();

                    $query = ProductBatch::query()
                        ->where('medicine_id', $medicine->id)
                        ->where('stock_location_id', $location->id);
                    $batchNumber = trim((string) ($line['batch_number'] ?? ''));
                    if ($batchNumber !== '') {
                        $query->where('batch_number', $batchNumber);
                    }
                    $batch = $query->orderBy('expires_at')->first();

                    if ($batch === null) {
                        $batch = ProductBatch::query()->create([
                            'medicine_id' => $medicine->id,
                            'stock_location_id' => $location->id,
                            'branch_id' => $location->branch_id,
                            'batch_number' => $batchNumber !== '' ? $batchNumber : null,
                            'batch_key' => 'desktop-'.$payload['local_id'].'-'.$index,
                            'manufactured_at' => $line['manufactured_at'] ?? null,
                            'expires_at' => $line['expires_at'] ?? null,
                            'status' => 'active',
                            'received_quantity' => 0,
                            'available_quantity' => 0,
                            'purchase_cost' => $line['purchase_cost'],
                            'sale_price' => $line['sale_price'] ?? null,
                        ]);
                    }

                    $this->inventoryAdjustments->post(
                        $batch,
                        (string) $line['quantity'],
                        'purchase_receipt',
                        'Goods receipt '.$payload['receipt_number'].' synchronized from desktop.',
                        (int) $context->userId,
                        $idempotencyKey.':'.$index,
                    );
                }

                return [
                    'idempotency_key' => $idempotencyKey,
                    'status' => 'accepted',
                    'aggregate_type' => 'goods_receipt',
                    'local_id' => $payload['local_id'] ?? null,
                    'server_id' => $payload['receipt_number'],
                    'receipt_number' => $payload['receipt_number'],
                ];
            });
        } catch (ValidationException $exception) {
            return $this->rejected($idempotencyKey, 'validation_failed',
                (string) collect($exception->errors())->flatten()->first());
        } catch (ModelNotFoundException $exception) {
            return $this->rejected($idempotencyKey, 'reference_missing',
                'The goods receipt medicine or stock location could not be resolved.');
        } catch (Throwable $exception) {
            report($exception);

            return $this->rejected($idempotencyKey, 'server_error',
                'The server could not process this goods receipt.', retryable: true);
        }
    }

    private function pushMobileInvoicePayment(SyncAccessContext $context, bool $supplier, array $payload, string $key): array
    {
        try {
            $payment = app(MobileInvoicePaymentService::class)->record($context, $supplier, $key, $payload);

            return ['idempotency_key' => $key, 'status' => 'accepted', 'server_id' => (string) $payment->id];
        } catch (ValidationException $exception) {
            return $this->rejected($key, 'validation_failed', (string) collect($exception->errors())->flatten()->first());
        } catch (ModelNotFoundException) {
            return $this->rejected($key, 'reference_missing', 'The payment invoice, party or stock location no longer exists.');
        } catch (HttpExceptionInterface $exception) {
            return $this->rejected($key, $exception->getStatusCode() === 403 ? 'permission_denied' : 'payment_conflict', 'Payment permission or request identity could not be verified.');
        } catch (Throwable $exception) {
            report($exception);

            return $this->rejected($key, 'server_error', 'The server could not process this payment request.', retryable: true);
        }
    }

    private function pushSupplierPayment(
        SyncAccessContext $context,
        array $payload,
        string $idempotencyKey,
    ): array {
        if (! in_array('purchases.pay', $context->permissions, true)
            && ! in_array('purchases.manage', $context->permissions, true)) {
            return $this->rejected($idempotencyKey, 'permission_denied',
                'The signed-in pharmacy user cannot synchronize supplier payments.');
        }

        if (($payload['idempotency_key'] ?? null) !== $idempotencyKey) {
            return $this->rejected($idempotencyKey, 'idempotency_mismatch',
                'The event and payload idempotency keys do not match.');
        }

        $validator = Validator::make($payload, [
            'local_id' => ['required', 'string', 'max:64'],
            'invoice_number' => ['required', 'string', 'max:80'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'currency' => ['required', 'string', 'size:3'],
            'method' => ['required', Rule::in(['cash', 'bank', 'hawala', 'other'])],
            'reference' => ['nullable', 'string', 'max:160'],
            'paid_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        if ($validator->fails()) {
            return $this->rejected($idempotencyKey, 'validation_failed',
                (string) collect($validator->errors()->all())->first());
        }

        try {
            return $this->withinTenant($context, function () use (
                $context, $payload, $idempotencyKey
            ): array {
                $invoice = PurchaseInvoice::query()
                    ->where('invoice_number', trim((string) $payload['invoice_number']))
                    ->firstOrFail();

                $payment = app(RecordSupplierPayment::class)->record(
                    $invoice,
                    [
                        'amount' => $payload['amount'],
                        'currency' => strtoupper((string) $payload['currency']),
                        'method' => $payload['method'],
                        'reference' => $payload['reference'] ?? null,
                        'paid_at' => $payload['paid_at'],
                        'idempotency_key' => $idempotencyKey,
                        'notes' => $payload['notes'] ?? null,
                    ],
                    (int) $context->userId,
                );

                return [
                    'idempotency_key' => $idempotencyKey,
                    'status' => 'accepted',
                    'aggregate_type' => 'supplier_payment',
                    'local_id' => $payload['local_id'] ?? null,
                    'server_id' => $payment->id,
                    'payment_number' => $payment->payment_number,
                    'server_updated_at' => $payment->updated_at?->toISOString(),
                ];
            });
        } catch (ValidationException $exception) {
            return $this->rejected($idempotencyKey, 'validation_failed',
                (string) collect($exception->errors())->flatten()->first());
        } catch (ModelNotFoundException $exception) {
            return $this->rejected($idempotencyKey, 'reference_missing',
                'The supplier invoice could not be resolved.');
        } catch (Throwable $exception) {
            report($exception);

            return $this->rejected($idempotencyKey, 'server_error',
                'The server could not process this supplier payment.', retryable: true);
        }
    }

    private function pushInventoryAdjustment(
        SyncAccessContext $context,
        array $payload,
        string $idempotencyKey,
    ): array {
        if (! in_array('inventory.adjust', $context->permissions, true)
            && ! in_array('inventory.manage', $context->permissions, true)) {
            return $this->rejected($idempotencyKey, 'permission_denied',
                'The signed-in pharmacy user cannot synchronize inventory adjustments.');
        }

        if (($payload['idempotency_key'] ?? null) !== $idempotencyKey) {
            return $this->rejected($idempotencyKey, 'idempotency_mismatch',
                'The event and payload idempotency keys do not match.');
        }

        $validator = Validator::make($payload, [
            'local_id' => ['required', 'string', 'max:64'],
            'number' => ['required', 'string', 'max:80'],
            'stock_location_code' => ['required', 'string', 'max:60'],
            'medicine_code' => ['required', 'string', 'max:80'],
            'batch_number' => ['nullable', 'string', 'max:120'],
            'quantity_delta' => ['required', 'numeric', 'not_in:0'],
            'reason_code' => ['required', 'string', 'max:50'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        if ($validator->fails()) {
            return $this->rejected($idempotencyKey, 'validation_failed',
                (string) collect($validator->errors()->all())->first());
        }

        try {
            return $this->withinTenant($context, function () use (
                $context, $payload, $idempotencyKey
            ): array {
                $medicine = Medicine::query()
                    ->where('medicine_code', trim((string) $payload['medicine_code']))
                    ->firstOrFail();
                $location = StockLocation::query()
                    ->where('code', trim((string) $payload['stock_location_code']))
                    ->firstOrFail();
                $query = ProductBatch::query()
                    ->where('medicine_id', $medicine->id)
                    ->where('stock_location_id', $location->id);
                $batchNumber = trim((string) ($payload['batch_number'] ?? ''));
                if ($batchNumber !== '') {
                    $query->where('batch_number', $batchNumber);
                }
                $batch = $query->orderBy('expires_at')->firstOrFail();
                $adjustment = $this->inventoryAdjustments->post(
                    $batch,
                    (string) $payload['quantity_delta'],
                    trim((string) $payload['reason_code']),
                    trim((string) $payload['reason']),
                    (int) $context->userId,
                    $idempotencyKey,
                );

                return [
                    'idempotency_key' => $idempotencyKey,
                    'status' => 'accepted',
                    'aggregate_type' => 'inventory_adjustment',
                    'local_id' => $payload['local_id'] ?? null,
                    'server_id' => $adjustment->id,
                    'number' => $payload['number'],
                    'server_updated_at' => $adjustment->updated_at?->toISOString(),
                ];
            });
        } catch (ValidationException $exception) {
            return $this->rejected($idempotencyKey, 'validation_failed',
                (string) collect($exception->errors())->flatten()->first());
        } catch (ModelNotFoundException $exception) {
            return $this->rejected($idempotencyKey, 'reference_missing',
                'The inventory adjustment batch, medicine, or stock location could not be resolved.');
        } catch (Throwable $exception) {
            report($exception);

            return $this->rejected($idempotencyKey, 'server_error',
                'The server could not process this inventory adjustment.', retryable: true);
        }
    }

    private function pushSupplierReturn(
        SyncAccessContext $context,
        array $payload,
        string $idempotencyKey,
    ): array {
        if (! in_array('inventory.adjust', $context->permissions, true)
            && ! in_array('inventory.manage', $context->permissions, true)) {
            return $this->rejected($idempotencyKey, 'permission_denied',
                'The signed-in pharmacy user cannot synchronize supplier returns.');
        }

        if (($payload['idempotency_key'] ?? null) !== $idempotencyKey) {
            return $this->rejected($idempotencyKey, 'idempotency_mismatch',
                'The event and payload idempotency keys do not match.');
        }

        $validator = Validator::make($payload, [
            'local_id' => ['required', 'string', 'max:64'],
            'return_number' => ['required', 'string', 'max:80'],
            'return_date' => ['required', 'date'],
            'supplier_code' => ['required', 'string', 'max:60'],
            'stock_location_code' => ['required', 'string', 'max:60'],
            'medicine_code' => ['required', 'string', 'max:80'],
            'batch_number' => ['nullable', 'string', 'max:120'],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'total_cost' => ['required', 'numeric', 'min:0'],
            'source_invoice_number' => ['nullable', 'string', 'max:80'],
            'reason' => ['required', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($validator->fails()) {
            return $this->rejected($idempotencyKey, 'validation_failed',
                (string) collect($validator->errors()->all())->first());
        }

        try {
            return $this->withinTenant($context, function () use (
                $context, $payload, $idempotencyKey
            ): array {
                $medicine = Medicine::query()
                    ->where('medicine_code', trim((string) $payload['medicine_code']))
                    ->firstOrFail();

                $location = StockLocation::query()
                    ->where('code', trim((string) $payload['stock_location_code']))
                    ->firstOrFail();

                $batchQuery = ProductBatch::query()
                    ->where('medicine_id', $medicine->id)
                    ->where('stock_location_id', $location->id);

                $batchNumber = trim((string) ($payload['batch_number'] ?? ''));
                if ($batchNumber !== '') {
                    $batchQuery->where('batch_number', $batchNumber);
                }

                $batch = $batchQuery->orderBy('expires_at')->firstOrFail();
                $alreadyProcessed = StockMovement::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->exists();
                $quantity = (string) $payload['quantity'];
                $reason = 'Supplier return '.$payload['return_number'].': '.$payload['reason'];

                $adjustment = $this->inventoryAdjustments->post(
                    $batch,
                    '-'.$quantity,
                    'supplier_return',
                    $reason,
                    (int) $context->userId,
                    $idempotencyKey,
                );

                $invoiceNumber = trim((string) ($payload['source_invoice_number'] ?? ''));
                if (! $alreadyProcessed && $invoiceNumber !== '') {
                    $invoice = PurchaseInvoice::query()
                        ->where('invoice_number', $invoiceNumber)
                        ->first();
                    if ($invoice !== null) {
                        $invoice->balance_due = max(
                            0,
                            (float) $invoice->balance_due - (float) $payload['total_cost'],
                        );
                        $invoice->save();
                    }
                }

                return [
                    'idempotency_key' => $idempotencyKey,
                    'status' => 'accepted',
                    'aggregate_type' => 'supplier_return',
                    'local_id' => $payload['local_id'] ?? null,
                    'server_id' => $adjustment->id,
                    'return_number' => $payload['return_number'],
                    'server_updated_at' => $adjustment->updated_at?->toISOString(),
                ];
            });
        } catch (ValidationException $exception) {
            return $this->rejected($idempotencyKey, 'validation_failed',
                (string) collect($exception->errors())->flatten()->first());
        } catch (ModelNotFoundException $exception) {
            return $this->rejected($idempotencyKey, 'reference_missing',
                'The supplier return batch, medicine, or stock location could not be resolved.');
        } catch (Throwable $exception) {
            report($exception);

            return $this->rejected($idempotencyKey, 'server_error',
                'The server could not process this supplier return.', retryable: true);
        }
    }

    private function pushMedicineUpsert(
        SyncAccessContext $context,
        array $payload,
        string $idempotencyKey,
    ): array {
        if (! in_array('medicines.manage', $context->permissions, true)) {
            return $this->rejected(
                $idempotencyKey,
                'permission_denied',
                'The signed-in pharmacy user cannot synchronize medicine changes.',
            );
        }

        if (($payload['idempotency_key'] ?? null) !== $idempotencyKey) {
            return $this->rejected(
                $idempotencyKey,
                'idempotency_mismatch',
                'The event and payload idempotency keys do not match.',
            );
        }

        $validator = Validator::make($payload, [
            'local_id' => ['required', 'string', 'max:64'],
            'medicine_code' => ['required', 'string', 'max:80'],
            'barcode' => ['nullable', 'string', 'max:120'],
            'brand_name' => ['required', 'string', 'max:180'],
            'generic_name' => ['nullable', 'string', 'max:180'],
            'strength' => ['nullable', 'string', 'max:100'],
            'dosage_form' => ['nullable', 'string', 'max:80'],
            'purchase_unit' => ['required', 'string', 'max:50'],
            'sale_unit' => ['required', 'string', 'max:50'],
            'units_per_purchase_unit' => ['required', 'numeric', 'gt:0'],
            'reorder_level' => ['required', 'numeric', 'min:0'],
            'prescription_required' => ['required', 'boolean'],
            'batch_tracking_required' => ['required', 'boolean'],
            'expiry_tracking_required' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($validator->fails()) {
            return $this->rejected(
                $idempotencyKey,
                'validation_failed',
                (string) collect($validator->errors()->all())->first(),
            );
        }

        try {
            return $this->withinTenant($context, function () use (
                $payload,
                $idempotencyKey,
            ): array {
                $localId = trim((string) $payload['local_id']);
                $code = trim((string) $payload['medicine_code']);

                $medicine = Medicine::query()
                    ->where('desktop_source_id', $localId)
                    ->first();

                if ($medicine === null) {
                    $medicine = Medicine::query()
                        ->where('medicine_code', $code)
                        ->first();

                    if ($medicine !== null &&
                        filled($medicine->desktop_source_id) &&
                        $medicine->desktop_source_id !== $localId) {
                        return $this->rejected(
                            $idempotencyKey,
                            'identity_conflict',
                            'The medicine code is already linked to another desktop record.',
                        );
                    }
                }

                if ($medicine !== null &&
                    $this->isOlderDesktopRevision($medicine, $payload)) {
                    return $this->serverVersionWins($idempotencyKey, $medicine, 'medicine', $localId);
                }

                $barcode = blank($payload['barcode'] ?? null)
                    ? null
                    : trim((string) $payload['barcode']);

                if ($barcode !== null) {
                    $barcodeOwner = Medicine::query()
                        ->where('barcode', $barcode)
                        ->when(
                            $medicine !== null,
                            fn ($query) => $query->whereKeyNot($medicine->getKey()),
                        )
                        ->exists();

                    if ($barcodeOwner) {
                        return $this->rejected(
                            $idempotencyKey,
                            'validation_failed',
                            'The medicine barcode is already in use.',
                        );
                    }
                }

                $attributes = [
                    'desktop_source_id' => $localId,
                    'medicine_code' => $code,
                    'barcode' => $barcode,
                    'brand_name' => trim((string) $payload['brand_name']),
                    'generic_name' => blank($payload['generic_name'] ?? null)
                        ? null
                        : trim((string) $payload['generic_name']),
                    'strength' => blank($payload['strength'] ?? null)
                        ? null
                        : trim((string) $payload['strength']),
                    'dosage_form' => blank($payload['dosage_form'] ?? null)
                        ? null
                        : trim((string) $payload['dosage_form']),
                    'purchase_unit' => trim((string) $payload['purchase_unit']),
                    'sale_unit' => trim((string) $payload['sale_unit']),
                    'units_per_purchase_unit' => $payload['units_per_purchase_unit'],
                    'reorder_level' => $payload['reorder_level'],
                    'prescription_required' => (bool) $payload['prescription_required'],
                    'batch_tracking_required' => (bool) $payload['batch_tracking_required'],
                    'expiry_tracking_required' => (bool) $payload['expiry_tracking_required'],
                    'is_active' => (bool) $payload['is_active'],
                    'notes' => blank($payload['notes'] ?? null)
                        ? null
                        : trim((string) $payload['notes']),
                ];

                if ($medicine === null) {
                    $medicine = Medicine::query()->create($attributes);
                } else {
                    $medicine->update($attributes);
                }
                $this->recordAcceptedDesktopVersion($medicine, $payload);

                return [
                    'idempotency_key' => $idempotencyKey,
                    'status' => 'accepted',
                    'aggregate_type' => 'medicine',
                    'local_id' => $localId,
                    'server_id' => (string) $medicine->id,
                    'server_updated_at' => $medicine->updated_at?->toISOString(),
                ];
            });
        } catch (Throwable $exception) {
            report($exception);

            return $this->rejected(
                $idempotencyKey,
                'server_error',
                'The server could not synchronize the medicine.',
                retryable: true,
            );
        }
    }

    private function pushCustomerUpsert(
        SyncAccessContext $context,
        array $payload,
        string $idempotencyKey,
    ): array {
        if (! in_array('customers.manage', $context->permissions, true)) {
            return $this->rejected(
                $idempotencyKey,
                'permission_denied',
                'The signed-in pharmacy user cannot synchronize customer changes.',
            );
        }

        if (($payload['idempotency_key'] ?? null) !== $idempotencyKey) {
            return $this->rejected(
                $idempotencyKey,
                'idempotency_mismatch',
                'The event and payload idempotency keys do not match.',
            );
        }

        $validator = Validator::make($payload, [
            'local_id' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:180'],
            'phone' => ['nullable', 'string', 'max:64'],
            'email' => ['nullable', 'email', 'max:255'],
            'credit_limit' => ['required', 'numeric', 'min:0'],
            'is_active' => ['required', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($validator->fails()) {
            return $this->rejected(
                $idempotencyKey,
                'validation_failed',
                (string) collect($validator->errors()->all())->first(),
            );
        }

        try {
            return $this->withinTenant($context, function () use (
                $payload,
                $idempotencyKey,
            ): array {
                $localId = trim((string) $payload['local_id']);
                $email = blank($payload['email'] ?? null)
                    ? null
                    : Str::lower(trim((string) $payload['email']));
                $phone = blank($payload['phone'] ?? null)
                    ? null
                    : trim((string) $payload['phone']);

                $customer = Customer::query()
                    ->where('desktop_source_id', $localId)
                    ->first();

                if ($customer === null && $email !== null) {
                    $matches = Customer::query()
                        ->whereRaw('LOWER(email) = ?', [$email])
                        ->limit(2)
                        ->get();

                    if ($matches->count() === 1) {
                        $customer = $matches->first();
                    }
                }

                if ($customer === null && $phone !== null) {
                    $matches = Customer::query()
                        ->where('phone', $phone)
                        ->limit(2)
                        ->get();

                    if ($matches->count() === 1) {
                        $customer = $matches->first();
                    }
                }

                if ($customer !== null &&
                    filled($customer->desktop_source_id) &&
                    $customer->desktop_source_id !== $localId) {
                    return $this->rejected(
                        $idempotencyKey,
                        'identity_conflict',
                        'The customer is already linked to another desktop record.',
                    );
                }

                if ($customer !== null &&
                    $this->isOlderDesktopRevision($customer, $payload)) {
                    return $this->serverVersionWins($idempotencyKey, $customer, 'customer', $localId);
                }

                $attributes = [
                    'desktop_source_id' => $localId,
                    'name' => trim((string) $payload['name']),
                    'phone' => $phone,
                    'email' => $email,
                    'credit_limit' => $payload['credit_limit'],
                    'is_active' => (bool) $payload['is_active'],
                    'notes' => blank($payload['notes'] ?? null)
                        ? null
                        : trim((string) $payload['notes']),
                ];

                if ($customer === null) {
                    $customer = Customer::query()->create($attributes);
                } else {
                    $customer->update($attributes);
                }
                $this->recordAcceptedDesktopVersion($customer, $payload);

                return [
                    'idempotency_key' => $idempotencyKey,
                    'status' => 'accepted',
                    'aggregate_type' => 'customer',
                    'local_id' => $localId,
                    'server_id' => (string) $customer->id,
                    'server_updated_at' => $customer->updated_at?->toISOString(),
                ];
            });
        } catch (Throwable $exception) {
            report($exception);

            return $this->rejected(
                $idempotencyKey,
                'server_error',
                'The server could not synchronize the customer.',
                retryable: true,
            );
        }
    }

    /**
     * Compare the client's source edit timestamp with the previous accepted
     * desktop edit. Server updated_at is the time of delivery, not the time
     * the offline edit happened, so it cannot be used alone: several locally
     * queued changes might arrive after one another much later.
     *
     * A web edit after the last desktop acceptance updates updated_at but
     * not desktop_last_sync_server_at, allowing us to compare true edit times.
     */
    private function isOlderDesktopRevision(
        Medicine|Customer $record,
        array $payload,
    ): bool {
        $raw = $payload['local_updated_at'] ?? null;
        if (! is_string($raw) || trim($raw) === '') {
            return true; // Legacy clients cannot overwrite newer web data.
        }
        try {
            $clientTime = Carbon::parse($raw);
        } catch (Throwable) {
            return true;
        }
        if ($clientTime->greaterThan(now()->addMinutes(5))) {
            return true; // Protect against badly skewed local clocks.
        }

        $priorClient = $record->desktop_last_modified_at;
        if ($priorClient !== null && $clientTime->lessThanOrEqualTo($priorClient)) {
            return true;
        }

        $priorServer = $record->desktop_last_sync_server_at;
        $lastHash = (string) ($record->desktop_last_sync_hash ?? '');
        $contentChanged = $lastHash !== '' &&
            ! hash_equals($lastHash, $this->masterDataFingerprint($record));
        $changedOnServer = $priorServer === null ||
            $record->updated_at->greaterThan($priorServer) ||
            $contentChanged;

        return $changedOnServer &&
            $clientTime->lessThanOrEqualTo($record->updated_at);
    }

    private function recordAcceptedDesktopVersion(
        Medicine|Customer $record, array $payload,
    ): void {
        try {
            $localTime = filled($payload['local_updated_at'] ?? null)
                ? Carbon::parse($payload['local_updated_at'])
                : now();
        } catch (Throwable) {
            $localTime = now();
        }
        // Save source metadata without moving updated_at forward again.
        $record->timestamps = false;
        try {
            $record->forceFill([
                'desktop_last_modified_at' => $localTime,
                'desktop_last_sync_server_at' => $record->updated_at,
                'desktop_last_sync_hash' => $this->masterDataFingerprint($record->fresh()),
            ])->save();
        } finally {
            $record->timestamps = true;
        }
    }

    private function masterDataFingerprint(Medicine|Customer $record): string
    {
        $fields = $record instanceof Medicine
            ? [
                'desktop_source_id', 'medicine_code', 'barcode', 'brand_name',
                'generic_name', 'strength', 'dosage_form', 'purchase_unit',
                'sale_unit', 'units_per_purchase_unit', 'reorder_level',
                'prescription_required', 'batch_tracking_required',
                'expiry_tracking_required', 'is_active', 'notes',
            ]
            : ['desktop_source_id', 'name', 'phone', 'email',
                'credit_limit', 'is_active', 'notes'];

        $values = [];
        foreach ($fields as $field) {
            $values[$field] = $record->getRawOriginal($field);
        }

        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    private function serverVersionWins(
        string $key,
        Medicine|Customer $record,
        string $type,
        string $localId,
    ): array {
        return [
            'idempotency_key' => $key,
            'status' => 'accepted',
            'code' => 'server_newer',
            'aggregate_type' => $type,
            'local_id' => $localId,
            'server_id' => (string) $record->id,
            'server_updated_at' => $record->updated_at?->toISOString(),
        ];
    }

    private function resolveReferences(array $payload): array
    {
        $locationId = trim((string) ($payload['stock_location_id'] ?? ''));
        $location = $locationId === ''
            ? null
            : StockLocation::query()
                ->whereKey($locationId)
                ->first();

        if ($location === null) {
            $locationCode = trim((string) ($payload['stock_location_code'] ?? ''));
            if ($locationCode !== '') {
                $location = StockLocation::query()
                    ->where('code', $locationCode)
                    ->first();
            }
        }

        if ($location === null) {
            throw (new ModelNotFoundException)->setModel(
                StockLocation::class,
                [$locationId],
            );
        }

        $customerId = trim((string) ($payload['customer_id'] ?? ''));
        $customer = null;

        if ($customerId !== '') {
            $customer = Customer::query()
                ->whereKey($customerId)
                ->first();

            if ($customer === null) {
                $email = trim((string) ($payload['customer_email'] ?? ''));
                $phone = trim((string) ($payload['customer_phone'] ?? ''));

                if ($email !== '') {
                    $customer = Customer::query()
                        ->whereRaw('LOWER(email) = ?', [Str::lower($email)])
                        ->first();
                }

                if ($customer === null && $phone !== '') {
                    $matches = Customer::query()
                        ->where('phone', $phone)
                        ->limit(2)
                        ->get();

                    if ($matches->count() === 1) {
                        $customer = $matches->first();
                    }
                }

                if ($customer === null) {
                    throw (new ModelNotFoundException)->setModel(
                        Customer::class,
                        [$customerId],
                    );
                }
            }
        }

        $lines = [];
        foreach (($payload['lines'] ?? []) as $line) {
            if (! is_array($line)) {
                $lines[] = $line;

                continue;
            }

            $medicineId = trim((string) ($line['medicine_id'] ?? ''));
            $medicine = $medicineId === ''
                ? null
                : Medicine::query()
                    ->whereKey($medicineId)
                    ->first();

            if ($medicine === null) {
                $medicineCode = trim((string) ($line['medicine_code'] ?? ''));
                if ($medicineCode !== '') {
                    $medicine = Medicine::query()
                        ->where('medicine_code', $medicineCode)
                        ->first();
                }
            }

            if ($medicine === null) {
                throw (new ModelNotFoundException)->setModel(
                    Medicine::class,
                    [$medicineId],
                );
            }

            $line['medicine_id'] = (string) $medicine->id;
            $lines[] = $line;
        }

        return [
            'stock_location_id' => (string) $location->id,
            'customer_id' => $customer?->id,
            'lines' => $lines,
        ];
    }

    private function validationConflict(array $errors): array
    {
        $message = (string) (
            collect($errors)->flatten()->first()
            ?? 'The synchronized sale was rejected.'
        );

        if (array_key_exists('closing', $errors)) {
            return ['daily_closing_conflict', $message];
        }

        $normalized = Str::lower($message);

        if (Str::contains($normalized, [
            'insufficient eligible stock',
            'no sellable priced stock',
        ])) {
            return ['stock_conflict', $message];
        }

        return ['validation_failed', $message];
    }

    private function rejected(
        string $idempotencyKey,
        string $code,
        string $message,
        bool $retryable = false,
    ): array {
        return [
            'idempotency_key' => $idempotencyKey,
            'status' => 'rejected',
            'code' => $code,
            'message' => $message,
            'retryable' => $retryable,
        ];
    }
}
