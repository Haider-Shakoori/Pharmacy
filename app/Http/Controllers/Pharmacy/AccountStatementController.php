<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerSettlement;
use App\Models\JournalLine;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Services\Accounting\AllocateAccountPayment;
use App\Services\Accounting\ReverseAccountPayment;
use App\Services\Branches\WebBranchContext;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AccountStatementController extends Controller
{
    public function customer(Request $request, Customer $customer, WebBranchContext $branch): View
    {
        return $this->statement($request, $customer, 'accounts_receivable', false, $this->customerLocations($request, $branch));
    }

    public function supplier(Request $request, Supplier $supplier, WebBranchContext $branch): View
    {
        return $this->statement($request, $supplier, 'accounts_payable', true, $this->customerLocations($request, $branch));
    }

    public function customerReceipt(Customer $customer, CustomerSettlement $payment, Request $request, WebBranchContext $branch): View
    {
        $sale = $customer->sales()->whereKey($payment->sale_id)->firstOrFail();
        $branch->assertLocation($request, (string) $sale->stock_location_id);

        return view('pharmacy.accounts.receipt', ['party' => $customer, 'payment' => $payment, 'supplier' => false]);
    }

    public function supplierReceipt(Supplier $supplier, SupplierPayment $payment, Request $request, WebBranchContext $branch): View
    {
        abort_unless((string) $payment->supplier_id === (string) $supplier->id, 404);

        if ($branch->scoped($request)) {
            $invoiceLocation = $payment->invoice?->goodsReceipt?->stock_location_id;
            abort_unless($invoiceLocation && $payment->stock_location_id, 403);
            $branch->assertLocation($request, (string) $invoiceLocation);
            $branch->assertLocation($request, (string) $payment->stock_location_id);
        }

        return view('pharmacy.accounts.receipt', ['party' => $supplier, 'payment' => $payment, 'supplier' => true]);
    }

    public function customerBulk(Request $request, Customer $customer, AllocateAccountPayment $allocator, WebBranchContext $branch): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('pos.sell'), 403);

        return $this->bulk($request, $customer, $allocator, true, $this->customerLocations($request, $branch));
    }

    public function supplierBulk(Request $request, Supplier $supplier, AllocateAccountPayment $allocator, WebBranchContext $branch): RedirectResponse
    {
        return $this->bulk($request, $supplier, $allocator, false, $this->customerLocations($request, $branch));
    }

    private function bulk(Request $request, Customer|Supplier $party, AllocateAccountPayment $allocator, bool $customer, ?array $locations = null): RedirectResponse
    {
        $data = $request->validate([
            'stock_location_id' => ['nullable', 'exists:stock_locations,id'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,4', 'max:999999999999'],
            'currency' => ['required', 'alpha', 'size:3'],
            'method' => ['required', $customer ? 'in:cash,bank,mobile' : 'in:cash,bank,hawala,other'],
            'reference' => ['nullable', 'string', 'max:160'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        $data['currency'] = strtoupper($data['currency']);
        if ($customer) {
            unset($data['stock_location_id']);
        }
        $payments = $allocator->record($party, $data, $request->user()->id, $locations);
        if ($request->boolean('print')) {
            return redirect()->route('pharmacy.'.($customer ? 'customers' : 'suppliers').'.combined-receipt', [$party, 'payments' => implode(',', array_map(fn ($p) => $p->id, $payments))]);
        }

        return back()->with('success', __('accounts.payment_recorded'));
    }

    public function reverseCustomer(Request $request, Customer $customer, CustomerSettlement $payment, ReverseAccountPayment $service, WebBranchContext $branch): RedirectResponse
    {
        $sale = $customer->sales()->whereKey($payment->sale_id)->firstOrFail();
        $branch->assertLocation($request, (string) $sale->stock_location_id);
        $service->reverse($payment, $request->validate(['reason' => 'required|string|max:500'])['reason'], $request->user()->id);

        return back();
    }

    public function reverseSupplier(Request $request, Supplier $supplier, SupplierPayment $payment, ReverseAccountPayment $service, WebBranchContext $branch): RedirectResponse
    {
        abort_unless((string) $payment->supplier_id === (string) $supplier->id, 404);
        if ($branch->scoped($request)) {
            $location = $payment->invoice?->goodsReceipt?->stock_location_id;
            abort_unless($location && $payment->stock_location_id === $location, 403);
            $branch->assertLocation($request, (string) $location);
        }
        $service->reverse($payment, $request->validate(['reason' => 'required|string|max:500'])['reason'], $request->user()->id);

        return back();
    }

    public function customerCombined(Request $request, Customer $customer, WebBranchContext $branch): View
    {
        return $this->combined($request, $customer, true, $this->customerLocations($request, $branch));
    }

    public function supplierCombined(Request $request, Supplier $supplier, WebBranchContext $branch): View
    {
        return $this->combined($request, $supplier, false, $this->customerLocations($request, $branch));
    }

    private function combined(Request $request, Customer|Supplier $party, bool $customer, ?array $locations = null): View
    {
        $ids = array_unique(explode(',', $request->validate(['payments' => 'required|string|max:20000'])['payments']));
        $query = $customer ? CustomerSettlement::whereIn('sale_id', $party->sales()->when($locations !== null, fn ($q) => $q->whereIn('stock_location_id', $locations))->select('id')) : SupplierPayment::where('supplier_id', $party->id)
            ->when($locations !== null, fn ($q) => $q->whereIn('stock_location_id', $locations)->whereHas('invoice.goodsReceipt', fn ($r) => $r->whereIn('stock_location_id', $locations)));
        $payments = $query->whereIn('id', $ids)->with('paymentJournal')->get();
        abort_unless($payments->count() === count($ids) && $payments->pluck('currency')->unique()->count() === 1, 404);

        return view('pharmacy.accounts.combined', compact('party', 'payments', 'customer'));
    }

    private function customerLocations(Request $request, WebBranchContext $branch): ?array
    {
        return $branch->scoped($request) ? $branch->locations($request)->pluck('id')->all() : null;
    }

    private function statement(Request $request, Customer|Supplier $party, string $key, bool $payable, ?array $locations = null): View
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $lines = JournalLine::query()->with('entry')
            ->where('counterparty_type', $party::class)
            ->where('counterparty_id', $party->id)
            ->when($locations !== null, fn ($q) => $q->whereIn('stock_location_id', $locations))
            ->whereHas('account', fn ($q) => $q->where('system_key', $key))
            ->whereHas('entry', fn ($q) => $q->whereIn('status', ['posted', 'reversed'])->where('currency', 'AFN'))
            ->get()->sortBy(fn ($line) => $line->entry->business_date->toDateString().' '.$line->entry->occurred_at.' '.$line->id);
        $opening = BigDecimal::zero();
        $balance = BigDecimal::zero();
        $rows = [];
        foreach ($lines as $line) {
            $date = $line->entry->business_date->toDateString();
            if (! empty($filters['to']) && $date > $filters['to']) {
                continue;
            }
            $delta = BigDecimal::of($line->debit)->minus($line->credit);
            if ($payable) {
                $delta = $delta->negated();
            }
            $balance = $balance->plus($delta);
            if (! empty($filters['from']) && $date < $filters['from']) {
                $opening = $balance;

                continue;
            }
            $rows[] = ['line' => $line, 'balance' => (string) $balance];
        }

        $scoped = $locations !== null;

        return view('pharmacy.accounts.statement', compact('party', 'rows', 'opening', 'balance', 'filters', 'scoped'));
    }
}
