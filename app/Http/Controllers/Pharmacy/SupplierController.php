<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\StoreSupplierRequest;
use App\Http\Requests\Pharmacy\UpdateSupplierRequest;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Services\Branches\WebBranchContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SupplierController extends Controller
{
    public function index(Request $request, WebBranchContext $branch): View
    {
        $search = trim((string) $request->query('search'));
        $scoped = $branch->scoped($request);
        $ids = $scoped ? $branch->locations($request)->pluck('id')->all() : null;

        return view('pharmacy.purchasing.suppliers.index', [
            'suppliers' => Supplier::query()
                ->withCount(['purchaseOrders' => fn ($q) => $q->when($ids !== null, fn ($q) => $q->whereHas('receipts', fn ($r) => $r->whereIn('stock_location_id', $ids))),
                    'invoices' => fn ($q) => $q->when($ids !== null, fn ($q) => $q->whereHas('goodsReceipt', fn ($r) => $r->whereIn('stock_location_id', $ids)))])
                ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('whatsapp', 'like', "%{$search}%")))
                ->orderBy('name')
                ->paginate(config('pharmacy.performance.default_page_size'))
                ->withQueryString(),
            'search' => $search,
            'scoped' => $scoped,
        ]);
    }

    public function create(): View
    {
        return view('pharmacy.purchasing.suppliers.create');
    }

    public function store(StoreSupplierRequest $request): RedirectResponse
    {
        $supplier = Supplier::query()->create($request->validated());

        return redirect()->route('pharmacy.suppliers.edit', $supplier)->with('success', 'Supplier created.');
    }

    public function edit(Supplier $supplier, Request $request, WebBranchContext $branch): View
    {
        $scoped = $branch->scoped($request);
        $ids = $scoped ? $branch->locations($request)->pluck('id')->all() : null;
        $outstandingInvoices = $supplier->invoices()->with('goodsReceipt')->when($ids !== null, fn ($q) => $q->whereHas('goodsReceipt', fn ($r) => $r->whereIn('stock_location_id', $ids)))->where('balance_due', '>', 0)->whereNotIn('status', ['cancelled', 'paid'])->orderBy('invoice_date')->get();

        $settlements = SupplierPayment::query()->with('paymentJournal')->where('supplier_id', $supplier->id)
            ->when($ids !== null, fn ($q) => $q->whereIn('stock_location_id', $ids)->whereHas('invoice.goodsReceipt', fn ($r) => $r->whereIn('stock_location_id', $ids)))
            ->latest('paid_at')->paginate(20, ['*'], 'payments_page');

        return view('pharmacy.purchasing.suppliers.edit', compact('supplier', 'outstandingInvoices', 'settlements', 'scoped'));
    }

    public function update(UpdateSupplierRequest $request, Supplier $supplier, WebBranchContext $branch): RedirectResponse
    {
        abort_if($branch->scoped($request), 403);
        $supplier->update($request->validated());

        return back()->with('success', 'Supplier updated.');
    }
}
