<?php

namespace App\Services\Sales;

use App\Models\Customer;
use App\Models\DailyClosing;
use App\Models\Medicine;
use App\Models\Sale;
use App\Models\SaleBatchAllocation;
use App\Models\SaleLine;
use App\Models\SalePayment;
use App\Models\StockLocation;
use App\Models\User;
use App\Services\Accounting\OperationalAccountingService;
use App\Services\Branches\BranchAccessPolicy;
use App\Services\DailyClosing\BusinessDateResolver;
use App\Services\DailyClosing\DailyClosingService;
use App\Services\Inventory\FefoAllocator;
use App\Services\Settings\PharmacySettings;
use App\Support\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PosSaleService
{
    public function __construct(
        private readonly FefoAllocator $allocator,
        private readonly OperationalAccountingService $accounting,
        private readonly BusinessDateResolver $businessDates,
        private readonly DailyClosingService $dailyClosing,
        private readonly TenantContext $tenantContext,
        private readonly PharmacySettings $settings,
    ) {}

    public function checkout(User $user, array $data, bool $requireWebPrescriptionReview = false): Sale
    {
        $allowInactiveReferences = (bool) ($data['_allow_inactive_references'] ?? false);

        return DB::transaction(function () use ($user, $data, $allowInactiveReferences, $requireWebPrescriptionReview): Sale {
            User::query()->lockForUpdate()->findOrFail($user->id);
            if ($requireWebPrescriptionReview) {
                app(BranchAccessPolicy::class)->assertLocation($user, $data['stock_location_id']);
            }
            $existing = Sale::query()->where('idempotency_key', $data['idempotency_key'])->first();

            if ($existing) {
                if (($data['_authenticated_sync'] ?? false) && (
                    (string) $existing->created_by !== (string) $user->id
                    || (string) $existing->stock_location_id !== (string) $data['stock_location_id']
                    || $existing->status !== 'completed'
                )) {
                    throw ValidationException::withMessages(['idempotency_key' => 'The transaction key belongs to a different location or cashier, or is not completed.']);
                }
                if ($requireWebPrescriptionReview) {
                    app(BranchAccessPolicy::class)->assertLocation($user, $existing->stock_location_id);
                    if ((string) $existing->created_by !== (string) $user->id || (string) $existing->stock_location_id !== (string) $data['stock_location_id'] || $existing->status !== 'completed') {
                        throw ValidationException::withMessages(['idempotency_key' => __('pos_rx.checkout_conflict')]);
                    }
                }
                if (isset($data['walk_in_adjustment_v1'])) {
                    $hash = SyncedWalkInAdjustment::fingerprint($data);
                    if ((string) $existing->stock_location_id !== (string) $data['stock_location_id']
                        || (int) $existing->created_by !== (int) $user->id
                        || $existing->status !== 'completed'
                        || (isset($data['business_date']) && $existing->business_date->toDateString() !== $data['business_date'])
                        || ! str_starts_with((string) $existing->notes, SyncedWalkInAdjustment::AUDIT_PREFIX)
                        || ! str_ends_with((string) $existing->notes, '; hash='.$hash)) {
                        throw ValidationException::withMessages(['walk_in_adjustment_v1' => 'The existing sale does not match this adjustment.']);
                    }
                } elseif (str_starts_with((string) $existing->notes, SyncedWalkInAdjustment::AUDIT_PREFIX)) {
                    throw ValidationException::withMessages(['idempotency_key' => 'The existing adjusted sale requires its original event.']);
                }
                if (($data['_strict_branch_scope'] ?? false) && (
                    (string) $existing->stock_location_id !== (string) $data['stock_location_id']
                    || (int) $existing->created_by !== (int) $user->id
                    || $existing->status !== 'completed'
                )) {
                    throw ValidationException::withMessages(['idempotency_key' => 'The transaction key belongs to a different location or cashier.']);
                }

                if (isset($data['expected_checkout_total'])
                    && ! BigDecimal::of($existing->grand_total)->isEqualTo(BigDecimal::of((string) $data['expected_checkout_total']))) {
                    throw ValidationException::withMessages(['expected_checkout_total' => 'The accepted sale does not match the original confirmed total.']);
                }

                if (($data['_connected_checkout'] ?? false)
                    && ((string) $existing->customer_id !== (string) ($data['customer_id'] ?? '')
                        || ! BigDecimal::of($existing->due_total)->isEqualTo((string) $data['_expected_credit']))) {
                    throw ValidationException::withMessages(['idempotency_key' => 'The accepted customer or credit amount differs from the original confirmed sale.']);
                }

                return $existing->load(['lines.allocations.batch', 'payments', 'customer', 'location']);
            }

            $tenant = $this->tenantContext->tenant();
            $currentBusinessDate = $this->businessDates->resolve($tenant);
            $offlineBusinessDate = ($data['_authenticated_sync'] ?? false) ? ($data['business_date'] ?? null) : null;
            if ($offlineBusinessDate !== null && $offlineBusinessDate > $currentBusinessDate) {
                throw ValidationException::withMessages(['business_date' => 'Offline sale business date cannot be in the future.']);
            }
            $businessDate = $offlineBusinessDate ?? $currentBusinessDate;
            $locationQuery = StockLocation::query();
            if (! $allowInactiveReferences) {
                $locationQuery->where('is_active', true);
            }
            if ($data['_strict_branch_scope'] ?? false) {
                $locationQuery->whereHas('branch', fn ($query) => $query->where('is_active', true));
            }
            $location = $locationQuery->lockForUpdate()->findOrFail($data['stock_location_id']);
            if ($offlineBusinessDate !== null && DailyClosing::query()
                ->where('stock_location_id', $location->id)->whereDate('business_date', $businessDate)
                ->whereIn('status', ['finalized', 'approved'])->exists()) {
                throw ValidationException::withMessages(['closing' => 'This offline sale belongs to a finalized business day. Reopen and reconcile that day before retrying sync.']);
            }
            if ($this->dailyClosing->salesBlocked($location, $businessDate)) {
                throw ValidationException::withMessages([
                    'closing' => 'Sales are blocked because this business day is finalized. Reopen Daily Closing before posting another sale.',
                ]);
            }

            $customer = null;
            if (isset($data['customer_id'])) {
                $customerQuery = Customer::query();
                if (! $allowInactiveReferences) {
                    $customerQuery->where('is_active', true);
                }
                $customer = $customerQuery->lockForUpdate()->findOrFail($data['customer_id']);
            }

            if (isset($data['walk_in_adjustment_v1']) && (
                $customer !== null
                || ! $this->settings->sales($tenant)['allow_walk_in_total_override']
                || ! $user->hasPermission('pos.sell')
                || ! $user->hasPermission('pos.price_override')
            )) {
                throw ValidationException::withMessages(['walk_in_adjustment_v1' => 'Walk-in total adjustment is not authorized.']);
            }

            $hasPrescriptionItem = Medicine::query()
                ->whereIn('id', collect($data['lines'])->pluck('medicine_id'))
                ->where('prescription_required', true)
                ->exists();

            if ($hasPrescriptionItem && $requireWebPrescriptionReview) {
                WebPrescriptionReview::validate($user, $data);
            }

            if ($hasPrescriptionItem && blank($data['prescription_reference'] ?? null)) {
                throw ValidationException::withMessages([
                    'prescription_reference' => 'A prescription reference is required for prescription-only medicines.',
                ]);
            }

            $sale = Sale::query()->create([
                'sale_number' => $this->saleNumber($businessDate),
                'stock_location_id' => $location->id,
                'customer_id' => $customer?->id,
                'prescription_reference' => $data['prescription_reference'] ?? null,
                'prescriber_name' => $data['prescriber_name'] ?? null,
                'prescription_date' => $data['prescription_date'] ?? null,
                'business_date' => $businessDate,
                'status' => 'processing',
                'currency' => 'AFN',
                'subtotal' => 0,
                'discount_total' => 0,
                'tax_total' => 0,
                'grand_total' => 0,
                'paid_total' => 0,
                'due_total' => 0,
                'change_total' => 0,
                'payment_status' => 'unpaid',
                'idempotency_key' => $data['idempotency_key'],
                'notes' => $data['notes'] ?? null,
                'created_by' => $user->id,
            ]);

            if ($hasPrescriptionItem && $requireWebPrescriptionReview) {
                $sale->forceFill(['prescription_reviewed_by' => $user->id, 'prescription_reviewed_at' => now()])->save();
            }

            $subtotal = BigDecimal::zero();
            $discountTotal = BigDecimal::zero();
            $adjustmentLines = [];

            foreach ($data['lines'] as $index => $input) {
                $medicineQuery = Medicine::query();
                if (! $allowInactiveReferences) {
                    $medicineQuery->where('is_active', true);
                }
                $medicine = $medicineQuery->findOrFail($input['medicine_id']);
                $quantity = BigDecimal::of((string) $input['quantity']);
                $discount = BigDecimal::of((string) ($input['discount_amount'] ?? '0'));
                $overridePrice = (bool) ($input['override_price'] ?? false);

                if ($overridePrice && ! $user->hasPermission('pos.price_override')) {
                    throw ValidationException::withMessages([
                        "lines.$index.unit_price" => 'You do not have permission to override the sale price.',
                    ]);
                }

                if ($overridePrice && ! isset($input['unit_price'])) {
                    throw ValidationException::withMessages([
                        "lines.$index.unit_price" => 'Enter the override price.',
                    ]);
                }

                if ($discount->isGreaterThan(BigDecimal::zero()) && ! $user->hasPermission('pos.discount')) {
                    throw ValidationException::withMessages([
                        "lines.$index.discount_amount" => 'You do not have permission to apply discounts.',
                    ]);
                }

                $line = SaleLine::query()->create([
                    'sale_id' => $sale->id,
                    'medicine_id' => $medicine->id,
                    'description' => trim($medicine->brand_name.' '.($medicine->strength ?? '')),
                    'sale_unit' => $medicine->sale_unit,
                    'quantity' => $this->decimal($quantity),
                    'unit_price' => '0.0000',
                    'discount_amount' => '0.0000',
                    'tax_amount' => '0.0000',
                    'line_total' => '0.0000',
                    'cost_total' => '0.0000',
                    'prescription_required' => $medicine->prescription_required,
                ]);

                $allocations = $this->allocator->consume(
                    $medicine,
                    $location,
                    $this->decimal($quantity),
                    'sale',
                    $sale->id,
                    "sale:{$sale->id}:line:{$line->id}",
                    $user->id,
                    "POS {$sale->sale_number}",
                    true,
                );

                $costTotal = BigDecimal::zero();
                $lineSubtotal = BigDecimal::zero();
                $overrideUnitPrice = $overridePrice ? BigDecimal::of((string) $input['unit_price']) : null;

                foreach ($allocations as $allocation) {
                    $allocationQuantity = BigDecimal::of($allocation['quantity']);
                    $costTotal = $costTotal->plus(
                        $allocationQuantity->multipliedBy(BigDecimal::of($allocation['unit_cost'])),
                    );

                    $chargedUnitPrice = $overrideUnitPrice ?? BigDecimal::of((string) $allocation['unit_price']);
                    $allocationTotal = $allocationQuantity->multipliedBy($chargedUnitPrice);
                    $lineSubtotal = $lineSubtotal->plus($allocationTotal);

                    SaleBatchAllocation::query()->create([
                        'sale_line_id' => $line->id,
                        'product_batch_id' => $allocation['product_batch_id'],
                        'stock_movement_id' => $allocation['stock_movement_id'],
                        'quantity' => $allocation['quantity'],
                        'unit_cost' => $allocation['unit_cost'],
                        'unit_price' => $this->decimal($chargedUnitPrice),
                        'line_total' => $this->decimal($allocationTotal),
                    ]);
                }

                if ($discount->isGreaterThan($lineSubtotal)) {
                    throw ValidationException::withMessages([
                        "lines.$index.discount_amount" => 'Discount cannot exceed the line subtotal.',
                    ]);
                }

                $lineTotal = $lineSubtotal->minus($discount);
                $weightedUnitPrice = $lineSubtotal->dividedBy($quantity, 4, RoundingMode::HalfUp);
                $line->update([
                    'unit_price' => $this->decimal($weightedUnitPrice),
                    'discount_amount' => $this->decimal($discount),
                    'line_total' => $this->decimal($lineTotal),
                    'cost_total' => $this->decimal($costTotal),
                ]);

                $subtotal = $subtotal->plus($lineSubtotal);
                $discountTotal = $discountTotal->plus($discount);
                if (isset($data['walk_in_adjustment_v1'])) {
                    $adjustmentLines[] = $line;
                }
            }

            if (isset($data['walk_in_total'])) {
                if (! $requireWebPrescriptionReview || isset($data['walk_in_adjustment_v1']) || $customer !== null || ! $this->settings->sales($tenant)['allow_walk_in_total_override']
                    || ! $user->hasPermission('pos.price_override')) {
                    throw ValidationException::withMessages(['walk_in_total' => 'Walk-in total adjustment is not authorized.']);
                }

                $lines = $sale->lines()->with('allocations')->orderBy('id')->get();
                $base = BigDecimal::zero();
                $discountTotal = BigDecimal::zero();
                $weights = [];
                foreach ($lines as $line) {
                    $weights[$line->id] = $line->line_total;
                    $base = $base->plus($line->line_total);
                    $discountTotal = $discountTotal->plus($line->discount_amount);
                }
                $target = BigDecimal::of((string) $data['walk_in_total'])->toScale(4);
                $extra = $target->minus($base);
                if (! $base->isPositive() || $extra->isNegative()) {
                    throw ValidationException::withMessages(['walk_in_total' => 'The adjusted total cannot be below the original walk-in sale total.']);
                }

                $shares = WalkInTotalAllocator::distribute($weights, (string) $extra);
                foreach ($lines as $line) {
                    $net = BigDecimal::of($line->line_total)->plus($shares[$line->id]);
                    $gross = $net->plus($line->discount_amount);
                    $allocationWeights = $line->allocations->sortBy('id')->pluck('line_total', 'id')->all();
                    $allocatedBase = BigDecimal::zero();
                    foreach ($allocationWeights as $weight) {
                        $allocatedBase = $allocatedBase->plus($weight);
                    }
                    if (! $allocatedBase->isPositive() && ! $gross->isZero()) {
                        throw ValidationException::withMessages(['walk_in_total' => 'A line has no positive batch price to allocate.']);
                    }
                    $allocationTotals = WalkInTotalAllocator::distribute($allocationWeights, (string) $gross);
                    foreach ($line->allocations as $allocation) {
                        $allocationTotal = BigDecimal::of($allocationTotals[$allocation->id]);
                        $allocation->update([
                            'line_total' => (string) $allocationTotal,
                            'unit_price' => $this->decimal($allocationTotal->dividedBy($allocation->quantity, 4, RoundingMode::HalfUp)),
                        ]);
                    }
                    $line->update([
                        'line_total' => (string) $net,
                        'unit_price' => $this->decimal($gross->dividedBy($line->quantity, 4, RoundingMode::HalfUp)),
                    ]);
                }
                $subtotal = $target->plus($discountTotal);
                $audit = 'Walk-in total adjustment: '.$base.' -> '.$target.' AFN';
                if (filled($data['walk_in_total_reason'] ?? null)) {
                    $audit .= '; reason: '.trim($data['walk_in_total_reason']);
                }
                $notes = trim(($sale->notes ?? '')."\n".$audit);
                if (mb_strlen($notes) > 1000) {
                    throw ValidationException::withMessages(['notes' => 'Sale notes and adjustment audit exceed 1000 characters.']);
                }
                $sale->update(['notes' => $notes]);
            }

            $grandTotal = $subtotal->minus($discountTotal);
            if (isset($data['walk_in_adjustment_v1'])) {
                $grandTotal = SyncedWalkInAdjustment::apply($sale, $adjustmentLines, $data);
                $discountTotal = collect($adjustmentLines)->reduce(
                    static fn (BigDecimal $sum, SaleLine $line): BigDecimal => $sum->plus($line->discount_amount),
                    BigDecimal::zero(),
                );
                $subtotal = $grandTotal->plus($discountTotal);
            }
            if (isset($data['expected_checkout_total'])
                && ! $grandTotal->isEqualTo(BigDecimal::of((string) $data['expected_checkout_total']))) {
                throw ValidationException::withMessages(['expected_checkout_total' => 'The current sale total differs from the confirmed total. Review prices before submitting a new sale.']);
            }

            [$paidTotal, $dueTotal, $changeTotal] = $this->postSettlements(
                $sale,
                $user,
                $customer,
                $data['payments'],
                $grandTotal,
                ! ($data['_branch_no_credit'] ?? false) && $this->settings->sales($tenant)['allow_credit_sales'],
            );

            $sale->update([
                'subtotal' => $this->decimal($subtotal),
                'discount_total' => $this->decimal($discountTotal),
                'grand_total' => $this->decimal($grandTotal),
                'paid_total' => $this->decimal($paidTotal),
                'due_total' => $this->decimal($dueTotal),
                'change_total' => $this->decimal($changeTotal),
                'payment_status' => $dueTotal->isZero() ? 'paid' : ($paidTotal->isZero() ? 'credit' : 'partial'),
                'status' => 'completed',
                'completed_at' => now(),
            ]);

            $this->accounting->postSale($sale->fresh(['lines', 'payments']));

            return $sale->fresh(['lines.allocations.batch', 'payments', 'customer', 'location.branch']);
        });
    }

    private function postSettlements(Sale $sale, User $user, ?Customer $customer, array $payments, BigDecimal $grandTotal, bool $allowCreditSales): array
    {
        $paid = BigDecimal::zero();
        $credit = BigDecimal::zero();
        $hasCash = false;

        foreach ($payments as $payment) {
            $amount = BigDecimal::of((string) $payment['amount']);

            if ($payment['method'] === 'credit') {
                if (! $allowCreditSales) {
                    throw ValidationException::withMessages(['payments' => 'Credit sales are disabled in Pharmacy Settings.']);
                }

                if (! $customer) {
                    throw ValidationException::withMessages(['customer_id' => 'A customer is required for credit sales.']);
                }

                $credit = $credit->plus($amount);
            } else {
                $paid = $paid->plus($amount);
                $hasCash = $hasCash || $payment['method'] === 'cash';
            }

            SalePayment::query()->create([
                'sale_id' => $sale->id,
                'payment_number' => 'PAY-'.Str::upper(Str::ulid()),
                'method' => $payment['method'],
                'amount' => $this->decimal($amount),
                'currency' => 'AFN',
                'reference' => $payment['reference'] ?? null,
                'paid_at' => now(),
                'created_by' => $user->id,
            ]);
        }

        $settled = $paid->plus($credit);

        if ($settled->isLessThan($grandTotal)) {
            if (! $allowCreditSales) {
                throw ValidationException::withMessages(['payments' => 'Payments are short. Enable credit sales in Pharmacy Settings to allow an unpaid balance.']);
            }

            if (! $customer) {
                throw ValidationException::withMessages(['customer_id' => 'Select a customer to record the unpaid balance as credit.']);
            }

            $shortfall = $grandTotal->minus($settled);
            $credit = $credit->plus($shortfall);
            $settled = $settled->plus($shortfall);

            SalePayment::query()->create([
                'sale_id' => $sale->id,
                'payment_number' => 'PAY-'.Str::upper(Str::ulid()),
                'method' => 'credit',
                'amount' => $this->decimal($shortfall),
                'currency' => 'AFN',
                'reference' => null,
                'paid_at' => now(),
                'created_by' => $user->id,
            ]);
        }

        if ($credit->isGreaterThan(BigDecimal::zero())) {
            if (! $allowCreditSales) {
                throw ValidationException::withMessages(['payments' => 'Credit sales are disabled in Pharmacy Settings.']);
            }

            $outstanding = Sale::query()->where('customer_id', $customer->id)
                ->where('currency', 'AFN')->where('status', 'completed')
                ->lockForUpdate()->pluck('due_total')->reduce(fn (BigDecimal $sum, $due) => $sum->plus(BigDecimal::of($due)), BigDecimal::zero());
            if ($credit->plus($outstanding)->isGreaterThan(BigDecimal::of($customer->credit_limit))) {
                throw ValidationException::withMessages(['payments' => 'Outstanding debt plus this sale exceeds the customer credit limit.']);
            }

            if ($settled->isGreaterThan($grandTotal)) {
                throw ValidationException::withMessages(['payments' => 'Credit sales cannot exceed the sale total.']);
            }
        }

        $change = $settled->minus($grandTotal);

        if ($change->isGreaterThan(BigDecimal::zero()) && ! $hasCash) {
            throw ValidationException::withMessages(['payments' => 'Overpayment can only be returned as cash change.']);
        }

        return [$grandTotal->minus($credit), $credit, $change];
    }

    private function saleNumber(string $businessDate): string
    {
        return 'POS-'.str_replace('-', '', $businessDate).'-'.Str::upper(substr((string) Str::ulid(), -10));
    }

    private function decimal(BigDecimal $value): string
    {
        return (string) $value->toScale(4, RoundingMode::HalfUp);
    }
}
