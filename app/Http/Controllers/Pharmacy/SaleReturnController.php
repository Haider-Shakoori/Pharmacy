<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\StoreSaleReturnRequest;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Services\Access\BranchAccess;
use App\Services\Sales\SaleReturnService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SaleReturnController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->query('search'));

        return view('pharmacy.pos.returns-index', [
            'search' => $search,
            'returns' => BranchAccess::scope(SaleReturn::query(), $request->user())->with(['sale:id,sale_number,customer_id', 'sale.customer:id,name'])
                ->where('status', 'completed')
                ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                    ->where('return_number', 'like', "%{$search}%")
                    ->orWhereHas('sale', fn ($sales) => $sales->where('sale_number', 'like', "%{$search}%"))))
                ->latest('completed_at')->paginate(25)->withQueryString(),
            'sales' => BranchAccess::scope(Sale::query(), $request->user())->where('status', 'completed')
                ->when($search !== '', fn ($query) => $query->where('sale_number', 'like', "%{$search}%"))
                ->latest('completed_at')->limit(15)->get(['id', 'sale_number', 'grand_total', 'completed_at']),
        ]);
    }

    public function create(Sale $sale): View
    {
        BranchAccess::demand(auth()->user(), $sale->stock_location_id);
        abort_unless($sale->status === 'completed', 404);

        return view('pharmacy.pos.return', [
            'sale' => $sale->load([
                'lines.allocations.batch',
                'lines' => fn ($query) => $query->withSum([
                    'returnLines as returned_quantity' => fn ($query) => $query
                        ->whereHas('saleReturn', fn ($query) => $query->where('status', 'completed')),
                ], 'quantity'),
            ]),
        ]);
    }

    public function store(StoreSaleReturnRequest $request, Sale $sale, SaleReturnService $returns): RedirectResponse
    {
        BranchAccess::demand($request->user(), $sale->stock_location_id);
        $saleReturn = $returns->process($sale, $request->user(), $request->validated());

        return redirect()
            ->route('pharmacy.pos.receipt', $sale)
            ->with('success', "Return {$saleReturn->return_number} completed.");
    }
}
