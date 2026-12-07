<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\StoreBranchRequest;
use App\Http\Requests\Pharmacy\StoreStockLocationRequest;
use App\Models\Branch;
use App\Models\StockLocation;
use App\Services\Access\BranchAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class InventoryLocationController extends Controller
{
    public function index(): View
    {
        $user = auth()->user();
        $branches = Branch::query();
        if (BranchAccess::restricted($user)) {
            $branches->whereIn('id', $user->branches()->where('branches.is_active', true)->select('branches.id'));
        }

        return view('pharmacy.inventory.locations', [
            'branches' => $branches->with('locations')->orderByDesc('is_default')->orderBy('name')->get(),
        ]);
    }

    public function storeBranch(StoreBranchRequest $request): RedirectResponse
    {
        abort_if(BranchAccess::restricted($request->user()), 403);
        Branch::query()->create([
            ...$request->validated(),
            'is_default' => false,
            'is_active' => true,
        ]);

        return back()->with('success', 'Branch created.');
    }

    public function storeLocation(StoreStockLocationRequest $request): RedirectResponse
    {
        abort_if(BranchAccess::restricted($request->user()), 403);
        StockLocation::query()->create([
            ...$request->validated(),
            'is_default' => false,
            'is_active' => true,
        ]);

        return back()->with('success', 'Stock location created.');
    }
}
