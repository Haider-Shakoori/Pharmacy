@extends('layouts.pharmacy')

@section('title', 'Branches & Locations — Inventory')

@section('content')
<div class="mx-auto max-w-6xl space-y-5">
    <h1 class="text-3xl font-bold">{{ __('branch_access.branches') }}</h1>
    @if($errors->any())<div role="alert" class="rounded-xl bg-red-50 p-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif

    @if(!auth()->user()->branch_access_restricted)
    <div class="grid gap-5 lg:grid-cols-2">
        @if(auth()->user()->hasPermission('branches.create'))
        <section class="rounded-2xl border border-slate-200 bg-white p-5">
            <h2 class="font-bold">Add branch</h2><p class="mt-1 text-sm text-slate-500">{{ $branches->count() }} of {{ $branchLimit }} branches used.</p>
            <form method="POST" action="{{ route('pharmacy.inventory.branches.store') }}" class="mt-4 grid gap-3">
                @csrf
                <div class="grid gap-3 sm:grid-cols-2"><input name="code" required placeholder="Code" class="rounded-xl border border-slate-300 px-3 py-2.5"><input name="name" required placeholder="Branch name" class="rounded-xl border border-slate-300 px-3 py-2.5"></div>
                <input name="address" placeholder="Address" class="rounded-xl border border-slate-300 px-3 py-2.5">
                <button class="rounded-xl bg-teal-700 px-4 py-2.5 text-sm font-bold text-white disabled:cursor-not-allowed disabled:opacity-50" @disabled($branchLimit <= 0 || $branches->count() >= $branchLimit)>{{ $branchLimit <= 0 ? 'No branches assigned' : 'Create branch' }}</button>
            </form>
        </section>
        @endif

        @if(auth()->user()->hasPermission('branches.manage_locations'))
        <section class="rounded-2xl border border-slate-200 bg-white p-5">
            <h2 class="font-bold">Add stock location</h2>
            <form method="POST" action="{{ route('pharmacy.inventory.locations.store') }}" class="mt-4 grid gap-3">
                @csrf
                <select name="branch_id" required class="rounded-xl border border-slate-300 px-3 py-2.5"><option value="">Branch</option>@foreach ($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</select>
                <div class="grid gap-3 sm:grid-cols-2"><input name="code" required placeholder="Code" class="rounded-xl border border-slate-300 px-3 py-2.5"><input name="name" required placeholder="Location name" class="rounded-xl border border-slate-300 px-3 py-2.5"></div>
                <select name="kind" class="rounded-xl border border-slate-300 px-3 py-2.5">@foreach (['store','warehouse','shelf','quarantine','other'] as $kind)<option value="{{ $kind }}">{{ str($kind)->headline() }}</option>@endforeach</select>
                <button class="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-bold text-white">Create location</button>
            </form>
        </section>
        @endif
    </div>

    @endif
    <div class="space-y-4">
        @foreach ($branches as $branch)
            <section class="rounded-2xl border border-slate-200 bg-white p-5">
                <div class="flex justify-between"><div><h2 class="font-bold">{{ $branch->name }}</h2><p class="text-xs text-slate-500">{{ $branch->code }}{{ $branch->is_default ? ' · Default' : '' }}</p></div></div>
                @if(!auth()->user()->branch_access_restricted && auth()->user()->hasPermission('branches.edit'))
                    <details class="mt-3 rounded-lg border p-3"><summary class="cursor-pointer font-semibold">{{ __('branch_access.edit_branch') }}</summary>
                    <form method="POST" action="{{ route('pharmacy.inventory.branches.update', $branch) }}" class="mt-3 grid gap-2 sm:grid-cols-2">@csrf @method('PUT')
                        <input name="code" required value="{{ $branch->code }}" class="rounded-lg border p-2"><input name="name" required value="{{ $branch->name }}" class="rounded-lg border p-2">
                        <input name="address" value="{{ $branch->address }}" class="rounded-lg border p-2"><button class="rounded-lg bg-blue-700 p-2 font-semibold text-white">{{ __('branch_access.save_branch') }}</button>
                    </form></details>
                @endif
                @if(!auth()->user()->branch_access_restricted && auth()->user()->hasPermission('branches.deactivate') && !$branch->is_default)
                    <form method="POST" action="{{ route('pharmacy.inventory.branches.status', $branch) }}" class="mt-2">@csrf
                        <input type="hidden" name="is_active" value="{{ $branch->is_active ? 0 : 1 }}">
                        <button class="rounded-lg border px-3 py-2 text-sm font-semibold">{{ $branch->is_active ? __('branch_access.deactivate_branch') : __('branch_access.activate_branch') }}</button>
                    </form>
                @endif
                <div class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">@forelse ($branch->locations as $location)<div class="rounded-xl bg-slate-50 p-3 text-sm"><p class="font-semibold">{{ $location->name }}</p><p class="text-xs text-slate-500">{{ $location->code }} · {{ str($location->kind)->headline() }}{{ $location->is_default ? ' · Default' : '' }}</p></div>@empty<p class="text-sm text-slate-500">No stock locations.</p>@endforelse</div>
            </section>
        @endforeach
    </div>
</div>
@endsection
