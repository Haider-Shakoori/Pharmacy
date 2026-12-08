<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\StoreBranchRequest;
use App\Http\Requests\Pharmacy\StoreStockLocationRequest;
use App\Models\Branch;
use App\Models\StockLocation;
use App\Services\Access\BranchAccess;
use App\Services\Branches\BranchProvisioningService;
use App\Services\Inventory\HostedBranchProvisioner;
use App\Services\Subscriptions\ReleasedPolicyExecutionScope;
use App\Services\Subscriptions\TenantQuotaCapacityExceeded;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class InventoryLocationController extends Controller
{
    public function index(BranchProvisioningService $provisioning, Request $request): View
    {
        $user = $request->user();
        $branches = Branch::query();
        if (BranchAccess::restricted($user)) {
            $branches->whereIn('id', $user->branches()->where('branches.is_active', true)->select('branches.id'));
        }

        return view('pharmacy.inventory.locations', [
            'branches' => $branches->with('locations')->orderByDesc('is_default')->orderBy('name')->get(),
            'branchAllowance' => $provisioning->allowance(),
            'branchLimit' => $provisioning->limit(),
        ]);
    }

    public function storeBranch(StoreBranchRequest $request, BranchProvisioningService $provisioner): RedirectResponse
    {
        abort_if(BranchAccess::restricted($request->user()), 403);
        try {
            $provisioner->create($request->validated());
        } catch (TenantQuotaCapacityExceeded) {
            throw ValidationException::withMessages([
                'code' => __('This pharmacy has reached its active branch allowance.'),
            ]);
        }

        return back()->with('success', 'Branch and main stock location created.');
    }

    public function updateBranch(Request $request, Branch $branch): RedirectResponse
    {
        abort_if(BranchAccess::restricted($request->user()), 403);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:60', Rule::unique('branches', 'code')->ignore($branch->id)],
            'name' => ['required', 'string', 'max:160'],
            'address' => ['nullable', 'string', 'max:255'],
        ]);
        if ($branch->is_default && $data['code'] !== $branch->code) {
            throw ValidationException::withMessages(['code' => 'The default branch code cannot change.']);
        }
        $branch->update($data);

        return back()->with('success', __('branch_access.branch_saved'));
    }

    public function webBranchStatus(Request $request, Branch $branch, HostedBranchProvisioner $provisioner): RedirectResponse
    {
        abort_if(BranchAccess::restricted($request->user()), 403);
        $input = $request->validate(['is_active' => ['required', 'boolean']]);
        $active = (bool) $input['is_active'];
        $current = Branch::query()->lockForUpdate()->findOrFail($branch->id);
        if (! $active && ($current->is_default || $current->code === 'MAIN' ||
            $current->locations()->exists() || DB::table('branch_user')->where('branch_id', $current->id)->exists())) {
            throw ValidationException::withMessages(['branch' => __('branch_access.deactivate_blocked')]);
        }
        if ((bool) $current->is_active !== $active) {
            if (config('tenant_quotas.enabled') === true ||
                app(ReleasedPolicyExecutionScope::class)->hasTenant(DB::connection('tenant'), app(TenantContext::class)->id())) {
                try {
                    $provisioner->setActive($current, $active);
                } catch (TenantQuotaCapacityExceeded) {
                    throw ValidationException::withMessages(['branch' => 'The active branch allowance is exhausted.']);
                }
            } else {
                // Legacy quotas count all branch records, including inactive ones.
                // This transition cannot create a branch or increase that count.
                $current->update(['is_active' => $active]);
            }
        }

        return back()->with('success', __('branch_access.branch_saved'));
    }

    public function branchStatus(Request $request, Branch $branch, HostedBranchProvisioner $provisioner): RedirectResponse
    {
        abort_if(BranchAccess::restricted($request->user()), 403);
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
        abort_if(BranchAccess::restricted($request->user()), 403);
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
