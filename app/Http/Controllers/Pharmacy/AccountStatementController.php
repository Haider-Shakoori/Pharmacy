<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerSettlement;
use App\Models\JournalLine;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoice;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Services\Access\BranchAccess;
use App\Services\Accounting\AllocateAccountPayment;
use App\Services\Accounting\ReverseAccountPayment;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AccountStatementController extends Controller
{
    public function customer(Request $request, Customer $customer): View
    {
        return $this->statement($request, $customer, 'accounts_receivable', false);
    }

    public function supplier(Request $request, Supplier $supplier): View
    {
        $batches = ProductBatch::query()->with('medicine')->where('supplier_id', $supplier->id)->where('available_quantity', '>', 0)->orderBy('expires_at')->get();
        $invoices = PurchaseInvoice::query()->where('supplier_id', $supplier->id)->latest('invoice_date')->get(['id', 'invoice_number']);

        return $this->statement($request, $supplier, 'accounts_payable', true, compact('batches', 'invoices'));
    }

    public function customerReceipt(Customer $customer, CustomerSettlement $payment): View
    {
        abort_unless($customer->sales()->whereKey($payment->sale_id)->exists(), 404);

        BranchAccess::demand(auth()->user(), Sale::query()->findOrFail($payment->sale_id)->stock_location_id);

        return view('pharmacy.accounts.receipt', ['party' => $customer, 'payment' => $payment, 'supplier' => false]);
    }

    public function supplierReceipt(Supplier $supplier, SupplierPayment $payment): View
    {
        abort_unless((string) $payment->supplier_id === (string) $supplier->id, 404);

        return view('pharmacy.accounts.receipt', ['party' => $supplier, 'payment' => $payment, 'supplier' => true]);
    }

    public function customerBulk(Request $request, Customer $customer, AllocateAccountPayment $allocator): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('pos.sell'), 403);

        return $this->bulk($request, $customer, $allocator, true);
    }

    public function supplierBulk(Request $request, Supplier $supplier, AllocateAccountPayment $allocator): RedirectResponse
    {
        return $this->bulk($request, $supplier, $allocator, false);
    }

    private function bulk(Request $request, Customer|Supplier $party, AllocateAccountPayment $allocator, bool $customer): RedirectResponse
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
        $payments = $allocator->record($party, $data, $request->user()->id);
        if ($request->boolean('print')) {
            return redirect()->route('pharmacy.'.($customer ? 'customers' : 'suppliers').'.combined-receipt', [$party, 'payments' => implode(',', array_map(fn ($p) => $p->id, $payments))]);
        }

        return back()->with('success', __('accounts.payment_recorded'));
    }

    public function reverseCustomer(Request $request, Customer $customer, CustomerSettlement $payment, ReverseAccountPayment $service): RedirectResponse
    {
        abort_unless($customer->sales()->whereKey($payment->sale_id)->exists(), 404);
        $service->reverse($payment, $request->validate(['reason' => 'required|string|max:500'])['reason'], $request->user()->id);

        return back();
    }

    public function reverseSupplier(Request $request, Supplier $supplier, SupplierPayment $payment, ReverseAccountPayment $service): RedirectResponse
    {
        abort_unless((string) $payment->supplier_id === (string) $supplier->id, 404);
        $service->reverse($payment, $request->validate(['reason' => 'required|string|max:500'])['reason'], $request->user()->id);

        return back();
    }

    public function customerCombined(Request $request, Customer $customer): View
    {
        return $this->combined($request, $customer, true);
    }

    public function supplierCombined(Request $request, Supplier $supplier): View
    {
        return $this->combined($request, $supplier, false);
    }

    private function combined(Request $request, Customer|Supplier $party, bool $customer): View
    {
        $ids = array_unique(explode(',', $request->validate(['payments' => 'required|string|max:20000'])['payments']));
        $query = $customer ? CustomerSettlement::whereIn('sale_id', $party->sales()->select('id')) : SupplierPayment::where('supplier_id', $party->id);
        $payments = $query->whereIn('id', $ids)->with('paymentJournal')->get();
        abort_unless($payments->count() === count($ids) && $payments->pluck('currency')->unique()->count() === 1, 404);

        return view('pharmacy.accounts.combined', compact('party', 'payments', 'customer'));
    }

    private function statement(Request $request, Customer|Supplier $party, string $key, bool $payable, array $extra = []): View
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $lines = JournalLine::query()->with('entry')
            ->where('counterparty_type', $party::class)
            ->where('counterparty_id', $party->id)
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

        return view('pharmacy.accounts.statement', array_merge(compact('party', 'rows', 'opening', 'balance', 'filters'), $extra));
    }
}
