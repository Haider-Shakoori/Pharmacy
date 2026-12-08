<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\StoreUserRequest;
use App\Http\Requests\Pharmacy\UpdateUserRequest;
use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use App\Services\Subscriptions\HostedUserQuotaWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class UserController extends Controller
{
    public function index(): View
    {
        abort_if(auth()->user()->branch_access_restricted, 403);

        return view('pharmacy.users.index', [
            'users' => User::query()
                ->with('roles', 'branches')
                ->orderBy('name')
                ->paginate(config('pharmacy.performance.default_page_size')),
        ]);
    }

    public function create(): View
    {
        abort_if(auth()->user()->branch_access_restricted, 403);
        abort_unless(auth()->user()->hasPermission('branches.assign_users'), 403);

        return view('pharmacy.users.create', [
            'branches' => Branch::query()->where('is_active', true)->orderBy('name')->get(),
            'roles' => Role::query()->orderBy('name')->get(),
        ]);
    }

    public function store(StoreUserRequest $request, HostedUserQuotaWriter $users): RedirectResponse
    {
        $validated = $request->validated();
        $roleIds = $validated['role_ids'];
        $branchIds = array_key_exists('branch_access_restricted', $validated) ? ($validated['branch_ids'] ?? []) : null;
        unset($validated['role_ids'], $validated['branch_ids']);

        $validated['email'] = Str::lower($validated['email']);

        $user = $users->create($validated, $roleIds, $branchIds);

        return redirect()
            ->route('pharmacy.users.edit', $user)
            ->with('success', 'Pharmacy user created.');
    }

    public function edit(User $user): View
    {
        abort_if(auth()->user()->branch_access_restricted, 403);

        return view('pharmacy.users.edit', [
            'user' => $user->load('roles', 'branches'),
            'branches' => Branch::query()->where('is_active', true)->orderBy('name')->get(),
            'branchChoices' => Branch::query()->where('is_active', true)->orderBy('name')->get(),
            'branchDraft' => DB::table('branch_assignment_drafts')->where('user_id', $user->id)->first(),
            'roles' => Role::query()->orderBy('name')->get(),
        ]);
    }

    public function update(UpdateUserRequest $request, User $user, HostedUserQuotaWriter $users): RedirectResponse
    {
        $validated = $request->validated();
        $roleIds = $validated['role_ids'];
        $branchIds = array_key_exists('branch_access_restricted', $validated) ? ($validated['branch_ids'] ?? []) : null;
        unset($validated['role_ids'], $validated['branch_ids']);

        if (blank($validated['password'] ?? null)) {
            unset($validated['password']);
        }

        if ($request->user()->is($user) && ! $validated['is_active']) {
            return back()->withErrors(['is_active' => 'You cannot deactivate your own account.']);
        }

        $validated['email'] = Str::lower($validated['email']);

        if ($request->user()->is($user) && ($validated['branch_access_restricted'] ?? false)) {
            return back()->withErrors(['branch_access_restricted' => __('branch_access.self_restrict')]);
        }

        $users->update($user, $validated, $roleIds, branchIds: $branchIds);

        return back()->with('success', 'Pharmacy user updated.');
    }
}
