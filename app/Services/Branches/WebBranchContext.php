<?php

namespace App\Services\Branches;

use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class WebBranchContext
{
    public function __construct(private readonly BranchAccessPolicy $policy, private readonly TenantContext $tenant) {}

    public function selection(Request $request, User $user): ?string
    {
        $key = $this->key($user);
        $selected = $request->session()->get($key);
        $branches = $this->policy->branches($user)->orderByDesc('is_default')->orderBy('id');
        if (is_string($selected) && (clone $branches)->whereKey($selected)->exists()) {
            return $selected;
        }
        $request->session()->forget($key);

        return $user->branch_access_mode === 'assigned' ? $branches->value('id') : null;
    }

    public function select(Request $request, User $user, ?string $branch): void
    {
        if ($branch === null && $user->branch_access_mode !== 'all') {
            throw new AuthorizationException('Select an assigned branch.');
        }
        if ($branch !== null && ! $this->policy->branches($user)->whereKey($branch)->exists()) {
            throw new AuthorizationException('Branch not authorized.');
        }
        $request->session()->put($this->key($user), $branch);
    }

    public function scoped(Request $request): bool
    {
        return $request->user()->branch_access_mode !== 'all' || $this->selection($request, $request->user()) !== null;
    }

    public function locations(Request $request): Builder
    {
        $user = $request->user();
        $branch = $this->selection($request, $user);

        return $this->policy->locations($user)->when($branch !== null, fn ($q) => $q->where('branch_id', $branch));
    }

    public function assertLocation(Request $request, string $location): void
    {
        if ($this->scoped($request) && ! $this->locations($request)->whereKey($location)->exists()) {
            throw new AuthorizationException('Stock location is outside the current branch.');
        }
    }

    private function key(User $user): string
    {
        return 'branch.selection.'.$this->tenant->id().'.'.$user->id;
    }
}
