<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\ProductBatch;
use App\Models\StockLocation;
use App\Services\Branches\BranchAccessPolicy;
use App\Services\Branches\BranchTransferService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class BranchTransferController extends Controller
{
    public function index(Request $request, BranchTransferService $service, BranchAccessPolicy $policy): View
    {
        $user = $request->user();
        $transfers = $service->visible($user)->with(['source.branch', 'destination.branch', 'lines'])->latest('created_at')->paginate(25);
        $sourceIds = $policy->locations($user)->pluck('id');

        return view('pharmacy.branches.transfers', [
            'transfers' => $transfers,
            'sources' => $policy->locations($user)->with('branch')->orderBy('name')->get(),
            'destinations' => StockLocation::query()->with('branch')->where('is_active', true)->whereHas('branch', fn ($q) => $q->where('is_active', true))->orderBy('name')->get(),
            'batches' => $user->hasPermission('transfers.request') ? ProductBatch::query()->with(['medicine', 'location.branch'])->whereIn('stock_location_id', $sourceIds)->where('status', 'active')->where('available_quantity', '>', 0)->where(fn ($q) => $q->whereNull('expires_at')->orWhereDate('expires_at', '>=', today()))->orderBy('id')->limit(500)->get() : collect(),
            'sourceIds' => $sourceIds->all(),
        ]);
    }

    public function store(Request $request, BranchTransferService $service): RedirectResponse
    {
        $key = $request->validate(['action_key' => ['required', 'string', 'max:100']])['action_key'];
        $service->request((int) $request->user()->id, $request->only(['source_location_id', 'destination_location_id', 'lines', 'notes']), $key);

        return redirect()->route('pharmacy.transfers.index')->with('success', __('branches.transfer_saved'));
    }

    public function transition(Request $request, string $transfer, string $action, BranchTransferService $service): RedirectResponse
    {
        $data = $request->validate(['action_key' => ['required', 'string', 'max:100'], 'lines' => ['sometimes', 'array', 'max:100']]);
        $service->transition((int) $request->user()->id, $transfer, $action, $data['action_key'], $data['lines'] ?? []);

        return redirect()->route('pharmacy.transfers.index')->with('success', __('branches.transfer_saved'));
    }
}
