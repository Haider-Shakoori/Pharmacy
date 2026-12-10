<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\StoreSaleReturnRequest;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Services\Branches\WebBranchContext;
use App\Services\Sales\SaleReturnService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SaleReturnController extends Controller
{
    public function index(Request $request, WebBranchContext $branch): View
    {
        $returns = SaleReturn::query()->with('sale:id,sale_number')
            ->where('status', 'completed')
            ->when($branch->scoped($request), fn ($q) => $q->whereIn('stock_location_id', $branch->locations($request)->select('id'))->whereHas('sale', fn ($s) => $s->whereIn('stock_location_id', $branch->locations($request)->select('id'))))
            ->latest('completed_at')->paginate(25);

        return view('pharmacy.pos.returns-index', compact('returns'));
    }

    public function create(Sale $sale, Request $request, WebBranchContext $branch): View
    {
        $branch->assertLocation($request, (string) $sale->stock_location_id);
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

    public function store(StoreSaleReturnRequest $request, Sale $sale, SaleReturnService $returns, WebBranchContext $branch): RedirectResponse
    {
        $branch->assertLocation($request, (string) $sale->stock_location_id);
        $saleReturn = $returns->process($sale, $request->user(), $request->validated());

        return redirect()
            ->route('pharmacy.pos.receipt', $sale)
            ->with('success', "Return {$saleReturn->return_number} completed.");
    }
}
