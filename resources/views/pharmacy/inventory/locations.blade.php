@extends('layouts.pharmacy')

@section('title', 'Branches & Locations — Inventory')

@section('content')
<div class="mx-auto max-w-6xl space-y-5">
    <div><p class="text-sm font-semibold text-teal-700">Inventory setup</p><h1 class="mt-1 text-3xl font-bold">Branches & stock locations</h1><p class="mt-1 text-sm text-slate-500">Branches remain inside this pharmacy tenant; they are not separate SaaS tenants.</p></div>

    <div class="grid gap-5 lg:grid-cols-2">
        <section class="rounded-2xl border border-slate-200 bg-white p-5">
            <h2 class="font-bold">Add branch</h2>
            @php($branchUsed = $branchAllowance['active_only'] ? $branches->where('is_active', true)->count() : $branches->count())
            <p class="mt-1 text-sm text-slate-500">{{ $branchUsed }} of {{ $branchAllowance['limit'] }} {{ $branchAllowance['active_only'] ? 'active branches' : 'branches' }} used (subject to current license validation). A main stock location is created automatically.</p>
            <form method="POST" action="{{ route('pharmacy.inventory.branches.store') }}" class="mt-4 grid gap-3">
                @csrf
                <div class="grid gap-3 sm:grid-cols-2"><input name="code" required placeholder="Code" class="rounded-xl border border-slate-300 px-3 py-2.5"><input name="name" required placeholder="Branch name" class="rounded-xl border border-slate-300 px-3 py-2.5"></div>
                @error('code')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <input name="address" placeholder="Address" class="rounded-xl border border-slate-300 px-3 py-2.5">
                <button class="rounded-xl bg-teal-700 px-4 py-2.5 text-sm font-bold text-white disabled:cursor-not-allowed disabled:opacity-50" @disabled($branchAllowance['limit'] <= 0 || $branchUsed >= $branchAllowance['limit'])>Create branch</button>
            </form>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5">
            <h2 class="font-bold">Add stock location</h2>
            <form method="POST" action="{{ route('pharmacy.inventory.locations.store') }}" class="mt-4 grid gap-3">
                @csrf
                <select name="branch_id" required class="rounded-xl border border-slate-300 px-3 py-2.5"><option value="">Branch</option>@foreach ($branches->where('is_active', true) as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</select>
                <div class="grid gap-3 sm:grid-cols-2"><input name="code" required placeholder="Code" class="rounded-xl border border-slate-300 px-3 py-2.5"><input name="name" required placeholder="Location name" class="rounded-xl border border-slate-300 px-3 py-2.5"></div>
                <select name="kind" class="rounded-xl border border-slate-300 px-3 py-2.5">@foreach (['store','warehouse','shelf','quarantine','other'] as $kind)<option value="{{ $kind }}">{{ str($kind)->headline() }}</option>@endforeach</select>
                <button class="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-bold text-white">Create location</button>
            </form>
        </section>
    </div>

    <div class="space-y-4">
        @error('branch')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
        @foreach ($branches as $branch)
            <section class="rounded-2xl border border-slate-200 bg-white p-5">
                <div class="flex justify-between"><div><h2 class="font-bold">{{ $branch->name }}</h2><p class="text-xs text-slate-500">{{ $branch->code }}{{ $branch->is_default ? ' · Default' : '' }} · {{ $branch->is_active ? 'Active' : 'Inactive' }}</p></div>
                    @if (! $branch->is_default && (config('tenant_quotas.enabled') === true || config('license_channel_access.enabled') === true || config('license_released_mobile.enabled') === true))
                    <form method="POST" action="{{ route('pharmacy.inventory.branches.status', $branch) }}" onsubmit="return confirm('Change branch status? Existing records will be preserved.')">
                        @csrf @method('PATCH')
                        <input type="hidden" name="is_active" value="{{ $branch->is_active ? 0 : 1 }}">
                        <input type="hidden" name="confirm" value="1">
                        <button class="rounded-lg border px-3 py-2 text-sm font-semibold">{{ $branch->is_active ? 'Deactivate' : 'Reactivate' }}</button>
                    </form>
                    @endif
                </div>
                <div class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">@forelse ($branch->locations as $location)<div class="rounded-xl bg-slate-50 p-3 text-sm"><p class="font-semibold">{{ $location->name }}</p><p class="text-xs text-slate-500">{{ $location->code }} · {{ str($location->kind)->headline() }}{{ $location->is_default ? ' · Default' : '' }}</p></div>@empty<p class="text-sm text-slate-500">No stock locations.</p>@endforelse</div>
            </section>
        @endforeach
    </div>
</div>
@endsection
