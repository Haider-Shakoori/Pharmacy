<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\StoreBranchRequest;
use App\Http\Requests\Pharmacy\StoreStockLocationRequest;
use App\Models\Branch;
use App\Models\StockLocation;
use App\Services\Access\BranchAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use App\Support\Tenancy\TenantContext;

class InventoryLocationController extends Controller
{
    public function index(TenantContext $tenantContext): View
    {
        $user = auth()->user();
        abort_unless($user->hasPermission('branches.view'), 403);
        $branches = Branch::query();
        if (BranchAccess::restricted($user)) {
            $branches->whereIn('id', $user->branches()->where('branches.is_active', true)->select('branches.id'));
        }

        return view('pharmacy.inventory.locations', [
            'branches' => $branches->with('locations')->orderByDesc('is_default')->orderBy('name')->get(),
            'branchLimit' => (int) ($tenantContext->tenant()->subscription()->with('plan')->first()?->plan?->max_branches ?? 0),
        ]);
    }

    public function storeBranch(StoreBranchRequest $request, TenantContext $tenantContext): RedirectResponse
    {
        abort_if(BranchAccess::restricted($request->user()), 403);
        $limit = (int) ($tenantContext->tenant()->subscription()->with('plan')->first()?->plan?->max_branches ?? 0);
        abort_if($limit <= 0 || Branch::query()->count() >= $limit, 403, 'Your subscription does not allow another branch.');

        Branch::query()->create([
            ...$request->validated(),
            'is_default' => false,
            'is_active' => true,
        ]);

        return back()->with('success', 'Branch created.');
    }

    public function updateBranch(Request $request, Branch $branch): RedirectResponse
    {
        abort_if(BranchAccess::restricted($request->user()), 403);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:60', Rule::unique('branches', 'code')->ignore($branch->id)],
            'name' => ['required', 'string', 'max:160'],
            'address' => ['nullable', 'string', 'max:255'],
        ]);
        $branch->update($data);

        return back()->with('success', __('branch_access.branch_saved'));
    }

    public function setBranchStatus(Request $request, Branch $branch): RedirectResponse
    {
        abort_if(BranchAccess::restricted($request->user()), 403);
        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        DB::transaction(function () use ($branch, $data): void {
            $locked = Branch::query()->lockForUpdate()->findOrFail($branch->id);
            if (! $data['is_active'] && ($locked->is_default || $locked->locations()->exists() || DB::table('branch_user')->where('branch_id', $locked->id)->exists())) {
                throw ValidationException::withMessages(['branch' => __('branch_access.deactivate_blocked')]);
            }
            $locked->update(['is_active' => $data['is_active']]);
        });

        return back()->with('success', __('branch_access.branch_saved'));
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
