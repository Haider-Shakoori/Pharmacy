<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\StoreBranchRequest;
use App\Http\Requests\Pharmacy\StoreStockLocationRequest;
use App\Models\Branch;
use App\Models\StockLocation;
use App\Services\Branches\BranchProvisioningService;
use App\Services\Inventory\HostedBranchProvisioner;
use App\Services\Subscriptions\ReleasedPolicyExecutionScope;
use App\Services\Subscriptions\TenantQuotaCapacityExceeded;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class InventoryLocationController extends Controller
{
    public function index(BranchProvisioningService $provisioning): View
    {
        return view('pharmacy.inventory.locations', [
            'branches' => Branch::query()->with('locations')->orderByDesc('is_default')->orderBy('name')->get(),
            'branchLimit' => $provisioning->limit(),
            'branchUsage' => $provisioning->usage(),
        ]);
    }

    public function storeBranch(StoreBranchRequest $request, BranchProvisioningService $provisioning): RedirectResponse
    {
        try {
            $provisioning->create($request->validated());
        } catch (TenantQuotaCapacityExceeded) {
            throw ValidationException::withMessages([
                'code' => __('This pharmacy has reached its active branch allowance.'),
            ]);
        }

        return back()->with('success', 'Branch and main stock location created.');
    }

    public function branchStatus(Request $request, Branch $branch, HostedBranchProvisioner $provisioner): RedirectResponse
    {
        abort_unless(config('tenant_quotas.enabled') === true ||
            app(ReleasedPolicyExecutionScope::class)
                ->hasTenant(DB::connection('tenant'), app(TenantContext::class)->id()), 404);
        $input = $request->validate(['is_active' => ['required', 'boolean'], 'confirm' => ['required', 'accepted']]);
        try {
            $provisioner->setActive($branch, (bool) $input['is_active']);
        } catch (TenantQuotaCapacityExceeded) {
            throw ValidationException::withMessages(['branch' => 'The active branch allowance is exhausted.']);
        }

        return back()->with('success', 'Branch status updated. Existing records were retained.');
    }

    public function storeLocation(StoreStockLocationRequest $request): RedirectResponse
    {
        $input = $request->validated();
        DB::connection('tenant')->transaction(function () use ($input): void {
            $branch = Branch::query()->lockForUpdate()->findOrFail($input['branch_id']);
            if (! $branch->is_active) {
                throw ValidationException::withMessages(['branch_id' => 'Select an active branch.']);
            }
            StockLocation::query()->create([
                ...$input, 'is_default' => false, 'is_active' => true,
            ]);
        });

        return back()->with('success', 'Stock location created.');
    }
}
