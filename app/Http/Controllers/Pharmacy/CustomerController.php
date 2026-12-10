<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\StoreCustomerRequest;
use App\Http\Requests\Pharmacy\UpdateCustomerRequest;
use App\Models\Customer;
use App\Models\CustomerSettlement;
use App\Models\Sale;
use App\Services\Branches\WebBranchContext;
use App\Services\Sales\RecordCustomerSettlement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CustomerController extends Controller
{
    public function index(Request $request, WebBranchContext $branch): View
    {
        $search = trim((string) $request->query('search'));
        $scoped = $branch->scoped($request);
        $locations = $scoped ? $branch->locations($request)->pluck('id')->all() : null;

        return view('pharmacy.customers.index', [
            'customers' => Customer::query()
                ->withCount(['sales' => fn ($query) => $query->where('status', 'completed')->when($locations !== null, fn ($q) => $q->whereIn('stock_location_id', $locations))])
                ->withSum(['sales as outstanding_credit' => fn ($query) => $query->where('status', 'completed')->when($locations !== null, fn ($q) => $q->whereIn('stock_location_id', $locations))], 'due_total')
                ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")))
                ->orderBy('name')
                ->paginate(config('pharmacy.performance.default_page_size'))
                ->withQueryString(),
            'search' => $search,
            'scoped' => $scoped,
        ]);
    }

    public function create(): View
    {
        return view('pharmacy.customers.create');
    }

    public function store(StoreCustomerRequest $request): RedirectResponse
    {
        $customer = Customer::query()->create($request->validated());

        return redirect()->route('pharmacy.customers.show', $customer)->with('success', 'Customer created.');
    }

    public function show(Customer $customer, Request $request, WebBranchContext $branch): View
    {
        $scoped = $branch->scoped($request);
        $query = $customer->sales()->where('status', 'completed')
            ->when($scoped, fn ($q) => $q->whereIn('stock_location_id', $branch->locations($request)->select('id')));
        $sales = (clone $query)->latest('completed_at')->paginate(20);

        return view('pharmacy.customers.show', [
            'customer' => $customer,
            'scoped' => $scoped,
            'settlements' => CustomerSettlement::query()->with('paymentJournal')->whereIn('sale_id', (clone $query)->select('id'))->latest('paid_at')->paginate(20, ['*'], 'payments_page'),
            'outstandingSales' => (clone $query)->where('due_total', '>', 0)->orderBy('business_date')->get(),
            'sales' => $sales,
            'salesTotal' => (string) (clone $query)->sum('grand_total'),
            'outstandingCredit' => (string) (clone $query)->sum('due_total'),
        ]);
    }

    public function receivePayment(Request $request, Customer $customer, RecordCustomerSettlement $recorder, WebBranchContext $branch): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('pos.sell'), 403);
        $data = $request->validate([
            'sale_id' => ['required', 'string'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,4', 'max:999999999999'],
            'method' => ['required', 'in:cash,bank,mobile'],
            'reference' => ['nullable', 'string', 'max:160'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        $saleId = $data['sale_id'];
        $sale = Sale::query()->where('customer_id', $customer->id)->where('status', 'completed')->findOrFail($saleId);
        $branch->assertLocation($request, (string) $sale->stock_location_id);
        unset($data['sale_id']);
        $payment = $recorder->record($customer, $saleId, $data, $request->user()->id);
        if ($request->boolean('print')) {
            return redirect()->route('pharmacy.customers.payments.receipt', [$customer, $payment, 'print' => 1]);
        }

        return back()->with('success', __('accounts.payment_recorded'));
    }

    public function edit(Customer $customer): View
    {
        return view('pharmacy.customers.edit', compact('customer'));
    }

    public function update(UpdateCustomerRequest $request, Customer $customer): RedirectResponse
    {
        $customer->update($request->validated());

        return back()->with('success', 'Customer updated.');
    }
}
