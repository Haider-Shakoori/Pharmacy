@extends('layouts.pharmacy')
@section('title', __('branches.workspace'))
@section('content')
<div class="mx-auto max-w-5xl space-y-5">
    <h1 class="text-3xl font-bold">{{ __('branches.workspace') }}</h1>
    <p class="text-sm text-slate-500">{{ __('branches.scope_help') }}</p>
    <form method="POST" action="{{ route('pharmacy.branches.select') }}" class="flex flex-wrap items-end gap-3 rounded-xl border border-slate-200 bg-white p-4">
        @csrf
        <label class="block"><span class="text-sm font-semibold">{{ __('branches.select') }}</span>
        <select name="branch_id" class="mt-1 block rounded-xl border border-slate-300 px-4 py-2">
            @if(auth()->user()->branch_access_mode === 'all')<option value="">{{ __('branches.all') }}</option>@endif
            @foreach($branches as $branch)<option value="{{ $branch->id }}" @selected($selection === $branch->id)>{{ $branch->name }}</option>@endforeach
        </select></label>
        <button class="rounded-xl bg-blue-700 px-4 py-2 text-white">{{ __('branches.apply') }}</button>
    </form>
    <div class="grid gap-3 sm:grid-cols-2">
        @foreach($locations as $location)<div class="rounded-xl border bg-white p-4"><strong>{{ $location->name }}</strong><p class="text-sm text-slate-500">{{ $location->code }}</p></div>@endforeach
    </div>
    <div class="flex flex-wrap gap-3">
        @if(auth()->user()->hasPermission('reports.view'))<a class="rounded-xl border px-4 py-2" href="{{ route('pharmacy.branches.reports.index') }}">{{ __('branches.financial_reports') }}</a>@endif
        @if(auth()->user()->hasAnyPermission(\App\Services\Branches\BranchTransferService::PERMISSIONS))<a class="rounded-xl border px-4 py-2" href="{{ route('pharmacy.transfers.index') }}">{{ __('branches.transfers') }}</a>@endif
        @if(auth()->user()->hasPermission('pos.sell'))<a class="rounded-xl bg-blue-700 px-4 py-2 text-white" href="{{ route('pharmacy.pos.index') }}">{{ __('pharmacy.nav.pos') }}</a><a class="rounded-xl border px-4 py-2" href="{{ route('pharmacy.pos.invoices') }}">{{ __('branches.invoices') }}</a>@endif
        @if(auth()->user()->hasPermission('inventory.manage'))<a class="rounded-xl border px-4 py-2" href="{{ route('pharmacy.inventory.index') }}">{{ __('pharmacy.nav.inventory') }}</a>@endif
    </div>
</div>
@endsection
