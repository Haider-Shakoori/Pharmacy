<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Branches\BranchAccessPolicy;
use App\Services\Branches\WebBranchContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

    public function draft(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->branch_access_mode === 'all' && $request->user()->hasPermission('users.manage'), 403);
        $data = $request->validate([
            'mode' => ['required', Rule::in(['all', 'assigned'])],
            'branch_ids' => ['required_if:mode,assigned', 'prohibited_if:mode,all', 'array', 'max:1000'],
            'branch_ids.*' => ['required', 'string', 'distinct', Rule::exists('branches', 'id')->where('is_active', true)],
        ]);
        abort_if($data['mode'] === 'assigned' && $request->user()->is($user), 422, 'You cannot restrict your own administrator account.');
        DB::table('branch_assignment_drafts')->updateOrInsert(['user_id' => $user->id], [
            'mode' => $data['mode'], 'branch_ids' => json_encode($data['branch_ids'] ?? [], JSON_THROW_ON_ERROR),
            'prepared_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return back()->with('success', __('branches.draft_saved'));
    }
}
