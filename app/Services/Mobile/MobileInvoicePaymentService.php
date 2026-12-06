<?php

namespace App\Services\Mobile;

use App\Models\Customer;
use App\Models\CustomerSettlement;
use App\Models\PurchaseInvoice;
use App\Models\Sale;
use App\Models\StockLocation;
use App\Models\SupplierPayment;
use App\Services\DailyClosing\BusinessDateResolver;
use App\Services\DailyClosing\DailyClosingService;
use App\Services\Purchasing\RecordSupplierPayment;
use App\Services\Sales\RecordCustomerSettlement;
use App\Services\Sync\SyncAccessContext;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MobileInvoicePaymentService
{
    public function __construct(
        private readonly RecordCustomerSettlement $customers,
        private readonly RecordSupplierPayment $suppliers,
        private readonly DailyClosingService $closing,
    ) {}

    /**
     * Mobile-specific exact-ID contract. Desktop's number-based event is
     * unchanged. A queued request is posted only on its original business day.
     */
    public function record(SyncAccessContext $context, bool $supplier, string $key, array $payload): CustomerSettlement|SupplierPayment
    {
        $permissions = $supplier ? ['purchases.manage', 'purchases.pay'] : ['customers.manage', 'pos.sell'];
        foreach ($permissions as $permission) {
            abort_unless(in_array($permission, $context->permissions, true), 403);
        }

        $data = Validator::make($payload, [
            'idempotency_key' => ['required', 'uuid', Rule::in([$key])],
            'invoice_id' => ['required', 'string', 'max:64'],
            'party_id' => ['required', 'string', 'max:64'],
            'actor_id' => ['required', 'string', Rule::in([(string) $context->userId])],
            'amount' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
            'expected_balance' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
            'currency' => ['required', 'regex:/^[A-Z]{3}$/'],
            'method' => ['required', Rule::in($supplier ? ['cash', 'bank', 'hawala', 'other'] : ['cash', 'bank', 'mobile'])],
            'stock_location_id' => [$supplier ? 'required' : 'nullable', 'string', 'max:64'],
            'business_date' => ['required', 'date_format:Y-m-d'],
            'reference' => ['nullable', 'string', 'max:160'],
        ])->validate();

        return $context->tenant->run(fn () => DB::transaction(function () use ($context, $supplier, $data, $key) {
            $invoice = $supplier
                ? PurchaseInvoice::query()->where('supplier_id', $data['party_id'])->lockForUpdate()->findOrFail($data['invoice_id'])
                : Sale::query()->where('customer_id', $data['party_id'])->lockForUpdate()->findOrFail($data['invoice_id']);
            $existing = ($supplier ? SupplierPayment::query() : CustomerSettlement::query())->where('idempotency_key', $key)->first();
            if ($existing) {
                $sameInvoice = $supplier ? $existing->purchase_invoice_id : $existing->sale_id;
                $sameDay = $supplier ? app(BusinessDateResolver::class)->resolve($context->tenant, $existing->paid_at) : $existing->business_date->toDateString();
                abort_unless(
                    (string) $sameInvoice === (string) $invoice->id
                    && (int) $existing->created_by === $context->userId
                    && $existing->currency === $data['currency']
                    && $existing->method === $data['method']
                    && BigDecimal::of($existing->amount)->isEqualTo(BigDecimal::of($data['amount']))
                    && (string) $existing->reference === (string) ($data['reference'] ?? '')
                    && $sameDay === $data['business_date']
                    && (! $supplier || (string) $existing->stock_location_id === (string) $data['stock_location_id']),
                    409,
                    'Payment key already belongs to a different request.',
                );

                return $existing;
            }
            if ($data['currency'] !== $invoice->currency || $data['business_date'] !== $this->closing->businessDate()) {
                throw ValidationException::withMessages(['business_date' => 'Payment currency or business day has changed; reconcile this request before retrying.']);
            }
            $due = $supplier ? $invoice->balance_due : $invoice->due_total;
            if (! BigDecimal::of($due)->isEqualTo(BigDecimal::of($data['expected_balance']))) {
                throw ValidationException::withMessages(['expected_balance' => 'Outstanding balance changed; synchronize and review before submitting a new request.']);
            }
            $common = [
                'amount' => $data['amount'],
                'method' => $data['method'],
                'reference' => $data['reference'] ?? null,
                'idempotency_key' => $key,
            ];
            if ($supplier) {
                if (! in_array($invoice->status, ['open', 'partially_paid'], true)) {
                    throw ValidationException::withMessages(['invoice_id' => 'Invoice cannot receive payment.']);
                }
                $location = StockLocation::query()->where('is_active', true)->findOrFail($data['stock_location_id']);
                if ($this->closing->salesBlocked($location, $data['business_date'])) {
                    throw ValidationException::withMessages(['business_date' => 'Daily closing has already been finalized.']);
                }

                return $this->suppliers->record($invoice, [
                    ...$common, 'currency' => $data['currency'], 'stock_location_id' => $location->id, 'paid_at' => now(),
                ], $context->userId);
            }
            $customer = Customer::query()->findOrFail($data['party_id']);

            return $this->customers->record($customer, $invoice->id, $common, $context->userId);
        }));
    }
}
