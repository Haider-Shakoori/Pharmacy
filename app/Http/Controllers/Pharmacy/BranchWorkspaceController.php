<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Branches\BranchAccessPolicy;
use App\Services\Branches\BranchAssignmentService;
use App\Services\Branches\WebBranchContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class BranchWorkspaceController extends Controller
{
    public function index(Request $request, BranchAccessPolicy $policy, WebBranchContext $context): View
    {
        return view('pharmacy.branches.workspace', [
            'branches' => $policy->branches($request->user())->orderBy('name')->get(),
            'selection' => $context->selection($request, $request->user()),
            'locations' => $context->locations($request)->orderBy('name')->get(),
        ]);
    }

    public function select(Request $request, WebBranchContext $context): RedirectResponse
    {
        $data = $request->validate(['branch_id' => ['nullable', 'string', 'max:26']]);
        $context->select($request, $request->user(), $data['branch_id'] ?? null);

        return redirect()->route('pharmacy.branches.workspace');
    }

    public function draft(Request $request, User $user, BranchAssignmentService $assignments): RedirectResponse
    {
        abort_unless($request->user()->branch_access_mode === 'all' && $request->user()->hasPermission('users.manage'), 403);
        $data = $request->validate([
            'mode' => ['required', Rule::in(['all', 'assigned'])],
            'branch_ids' => ['required_if:mode,assigned', 'prohibited_if:mode,all', 'array', 'max:1000'],
            'branch_ids.*' => ['required', 'string', 'distinct', Rule::exists('branches', 'id')->where('is_active', true)],
        ]);
        $assignments->saveDraft($request->user(), $user, $data['mode'], $data['branch_ids'] ?? []);

        return back()->with('success', __('branches.draft_saved'));
    }

    public function publish(Request $request, User $user, BranchAssignmentService $assignments): RedirectResponse
    {
        abort_unless(config('pharmacy.branch_management.live_assignment_publication') === true, 403);
        $data = $request->validate(['draft_digest' => ['required', 'regex:/^[a-f0-9]{64}$/'], 'confirm' => ['accepted']]);
        $assignments->publish($request->user(), $user, $data['draft_digest']);

        return back()->with('success', __('branches.assignment_published'));
    }
}
