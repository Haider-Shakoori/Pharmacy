@extends('layouts.pharmacy')
@section('title', __('pharmacy.nav.reports').' — '.__('pharmacy.product'))
@section('content')
<div class="space-y-5">
    <header><h1 class="text-2xl font-bold">{{ __('pharmacy.nav.reports') }}</h1><p class="text-sm text-slate-500">{{ __('branch_access.workspace_help') }}</p></header>
    <form method="GET" class="flex flex-wrap items-end gap-3 rounded-xl border bg-white p-4">
        <label class="text-sm">{{ __('branch_access.from') }}<input class="block rounded-lg border p-2" type="date" name="from" value="{{ $from }}"></label>
        <label class="text-sm">{{ __('branch_access.to') }}<input class="block rounded-lg border p-2" type="date" name="to" value="{{ $to }}"></label>
        <button class="rounded-lg bg-blue-700 px-4 py-2 font-bold text-white">{{ __('branch_access.filter') }}</button>
    </form>
    <div class="grid gap-3 sm:grid-cols-3">
        <div class="rounded-xl border bg-white p-4"><p>{{ __('branch_access.sales') }}</p><strong class="text-2xl">AFN {{ number_format((float) $salesTotal, 2) }}</strong></div>
        <div class="rounded-xl border bg-white p-4"><p>{{ __('branch_access.returns') }}</p><strong class="text-2xl">AFN {{ number_format((float) $returnsTotal, 2) }}</strong></div>
        <div class="rounded-xl border bg-white p-4"><p>{{ __('branch_access.stock_batches') }}</p><strong class="text-2xl">{{ $stockCount }}</strong></div>
    </div>
    @foreach(['sales' => $sales, 'returns' => $returns, 'movements' => $movements] as $type => $records)
        <section class="rounded-xl border bg-white p-4">
            <header class="mb-3 flex items-center justify-between gap-3"><h2 class="font-bold">{{ __('branch_access.'.$type) }}</h2><a class="rounded-lg border px-3 py-2 text-blue-700" href="{{ route('pharmacy.reports.export', compact('type','from','to')) }}">CSV</a></header>
            @forelse($records as $record)
                <div class="flex flex-wrap items-center justify-between gap-2 border-t py-3 text-sm">
                    @if($type === 'sales')
                        <span>{{ $record->sale_number }} · {{ $record->location?->name }}</span><strong>AFN {{ number_format((float) $record->grand_total, 2) }}</strong>
                    @elseif($type === 'returns')
                        <span>{{ $record->return_number }} · {{ $record->sale?->sale_number }}</span><strong>AFN {{ number_format((float) $record->refund_total, 2) }}</strong>
                    @else
                        <span>{{ $record->medicine?->brand_name }} · {{ $record->location?->name }}</span><strong>{{ $record->quantity_delta }}</strong>
                    @endif
                </div>
            @empty
                <p class="py-3 text-sm text-slate-500">{{ __('branch_access.no_records') }}</p>
            @endforelse
            {{ $records->links() }}
        </section>
    @endforeach
</div>
@endsection
