@extends('layouts.pharmacy')
@section('title', __('branch_access.heading').' — '.__('pharmacy.product'))
@section('content')
<div class="space-y-5">
    <div class="rounded-2xl border border-blue-100 bg-white p-5">
        <h1 class="text-2xl font-bold text-slate-900">{{ __('branch_access.workspace') }}</h1>
        <p class="mt-2 text-sm text-slate-600">{{ __('branch_access.workspace_help') }}</p>
        <div class="mt-3 flex flex-wrap gap-2">
            @forelse ($locations->pluck('branch.name')->unique() as $name)
                <span class="rounded-full bg-blue-50 px-3 py-1 text-sm font-semibold text-blue-800">{{ $name }}</span>
            @empty
                <p role="alert" class="rounded-lg bg-amber-50 p-3 text-amber-900">{{ __('branch_access.no_branches') }}</p>
            @endforelse
        </div>
    </div>
    <div class="grid gap-4 sm:grid-cols-3">
        <div class="rounded-2xl border bg-white p-5"><p class="text-sm text-slate-500">{{ __('pharmacy.stats.today_transactions') }}</p><p class="mt-2 text-2xl font-bold">{{ $salesCount }}</p></div>
        <div class="rounded-2xl border bg-white p-5"><p class="text-sm text-slate-500">{{ __('pharmacy.stats.today_sales') }}</p><p class="mt-2 text-2xl font-bold">AFN {{ number_format((float) $salesTotal, 2) }}</p></div>
        <div class="rounded-2xl border bg-white p-5"><p class="text-sm text-slate-500">{{ __('branch_access.stock_batches') }}</p><p class="mt-2 text-2xl font-bold">{{ $stockCount }}</p></div>
    </div>
    @if(auth()->user()->hasPermission('pos.sell'))
        <a href="{{ route('pharmacy.pos.index') }}" class="inline-flex rounded-xl bg-blue-700 px-5 py-3 font-bold text-white">{{ __('pharmacy.nav.pos') }}</a>
    @endif
    <section class="overflow-hidden rounded-2xl border bg-white">
        <h2 class="border-b p-4 font-bold">{{ __('pharmacy_ui.pos_recent_invoices') }}</h2>
        @forelse($recentSales as $sale)
            <div class="flex items-center justify-between gap-3 border-b p-4 text-sm">
                <span>{{ $sale->sale_number }} · {{ $sale->location?->name }}</span>
                <strong>AFN {{ number_format((float) $sale->grand_total, 2) }}</strong>
            </div>
        @empty
            <p class="p-4 text-sm text-slate-500">{{ __('pharmacy_ui.pos_no_invoices') }}</p>
        @endforelse
    </section>
</div>
@endsection
