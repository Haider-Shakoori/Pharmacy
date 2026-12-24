@extends('layouts.pharmacy')

@section('title', 'Inventory — '.__('pharmacy.product'))

@section('operations_ui', '1')
@section('content')
<div class="dt-ops mx-auto max-w-7xl space-y-5">
    <div class="ops-heading">
        <div>
            <p class="text-sm font-semibold text-blue-700">Batch-aware stock</p>
            <h1 class="mt-1 text-3xl font-bold tracking-tight">Inventory</h1>
            <p class="mt-1 text-sm text-slate-500">Batch stock, expiry, location and sales eligibility. Only active, unexpired batches with available quantity are eligible for normal FEFO allocation.</p>
        </div>
        @if(auth()->user()->branch_access_mode === 'all')<a href="{{ route('pharmacy.inventory.locations') }}" class="ops-secondary">Branches & locations</a>@endif
    </div>

    @if($totals !== null)
        <section class="ops-kpis" aria-label="{{ __('inventory_ui.stock_summary') }}">
            <article class="ops-kpi"><p>{{ __('inventory_ui.total_cost') }}</p><p>{{ number_format((float) $totals->stock_cost, 2) }} AFN</p><small>{{ $totals->batch_count }} {{ __('inventory_ui.on_hand_batches') }}</small></article>
            <article class="ops-kpi" data-tone="blue"><p>{{ __('inventory_ui.selling_value') }}</p><p>{{ number_format((float) $sellableTotals->selling_value, 2) }} AFN</p><small>{{ $sellableTotals->batch_count }} {{ __('inventory_ui.sellable_batches') }}</small></article>
            <article class="ops-kpi" data-tone="purple"><p>{{ __('inventory_ui.potential_profit') }}</p><p>{{ number_format((float) $sellableTotals->potential_profit, 2) }} AFN</p><small>{{ __('inventory_ui.profit_explanation') }}</small></article>
            <article class="ops-kpi" data-tone="green"><p>{{ __('inventory_ui.available_quantity') }}</p><p>{{ number_format((float) $totals->quantity, 2) }}</p><small>{{ __('operations_ui.all_authorized_stock') }}</small></article>
        </section>
    @endif
    <details class="ops-panel bg-white p-4">
        <summary class="cursor-pointer font-semibold text-sm">{{ __('inventory_ui.stock_summary') }} · FEFO</summary>
        <div class="mt-3">
    <div class="ops-kpis ops-policy">
        <div class="ops-kpi rounded-2xl border border-slate-200 bg-white p-4"><p class="text-xs font-semibold uppercase text-slate-500">Low-stock policy</p><p class="mt-2 text-xl font-bold">{{ $policy['low_stock_threshold'] }}</p></div>
        <div class="ops-kpi rounded-2xl border border-slate-200 bg-white p-4"><p class="text-xs font-semibold uppercase text-slate-500">Near-expiry window</p><p class="mt-2 text-xl font-bold">{{ $policy['near_expiry_days'] }} days</p></div>
        <div class="ops-kpi rounded-2xl border border-slate-200 bg-white p-4"><p class="text-xs font-semibold uppercase text-slate-500">FEFO</p><p class="mt-2 text-xl font-bold">{{ $policy['fefo_enabled'] ? 'Enabled' : 'Disabled' }}</p></div>
        <div class="ops-kpi rounded-2xl border border-slate-200 bg-white p-4"><p class="text-xs font-semibold uppercase text-slate-500">Expired sales</p><p class="mt-2 text-xl font-bold">{{ $policy['block_expired_sales'] ? 'Blocked' : 'Policy review' }}</p></div>
    </div>

        </div>
    </details>
    @if(auth()->user()->hasPermission('inventory.adjust') && auth()->user()->hasPermission('accounting.manage'))
        @include('pharmacy.partials.inventory-stock-import')
        @if(auth()->user()->branch_access_mode === 'all')
            @include('pharmacy.partials.opening-stock-ui')
        @endif
    @endif
    <div class="ops-actions">
        @foreach(['filtered', 'expired', 'low_stock'] as $type)
            <a class="ops-secondary" href="{{ route('pharmacy.inventory.export', array_merge(request()->only(['search','status','expiry','location','eligibility']), ['type' => $type])) }}">{{ __('inventory_import.export_'.$type) }}</a>
        @endforeach
    </div>

    <form method="GET" class="ops-filter ops-panel bg-white">
        <input name="search" value="{{ $search }}" placeholder="Medicine, code or batch" class="rounded-xl border border-slate-300 px-3 py-2.5 text-sm">
        <select name="status" class="rounded-xl border border-slate-300 px-3 py-2.5 text-sm">
            <option value="">All statuses</option>
            @foreach (['active','depleted','quarantined','recalled','damaged'] as $option)
                <option value="{{ $option }}" @selected($status === $option)>{{ str($option)->headline() }}</option>
            @endforeach
        </select>
        <select name="expiry" class="rounded-xl border border-slate-300 px-3 py-2.5 text-sm">
            <option value="">All expiry</option>
            <option value="expired" @selected($expiry === 'expired')>Expired</option>
            <option value="near" @selected($expiry === 'near')>Near expiry</option>
            <option value="no_expiry" @selected($expiry === 'no_expiry')>No expiry</option>
        </select>
        <select name="location" class="rounded-xl border border-slate-300 px-3 py-2.5 text-sm">
            <option value="">All locations</option>
            @foreach ($locations as $item)
                <option value="{{ $item->id }}" @selected($location === $item->id)>{{ $item->branch->name }} · {{ $item->name }}</option>
            @endforeach
        </select>
        <select name="eligibility" aria-label="Sale eligibility" class="rounded-xl border border-slate-300 px-3 py-2.5 text-sm">
            <option value="">All eligibility</option>
            <option value="sellable" @selected($eligibility === 'sellable')>FEFO eligible</option>
            <option value="blocked" @selected($eligibility === 'blocked')>Not sellable</option>
            <option value="low_batch" @selected($eligibility === 'low_batch')>{{ __('operations_ui.low_batches') }}</option>
        </select>
        <select name="per_page" aria-label="{{ __('inventory_import.page_size') }}" class="rounded-xl border border-slate-300 px-3 py-2.5 text-sm">
            @foreach([15,25,50,100] as $size)<option value="{{ $size }}" @selected($perPage === $size)>{{ $size }}</option>@endforeach
        </select>
        <button class="ops-primary">Filter</button>
        <a href="{{ route('pharmacy.inventory.index') }}" class="self-center text-center text-sm font-semibold text-blue-700 lg:col-span-full lg:justify-self-end">Clear filters</a>
    </form>

    <div class="ops-table overflow-hidden ops-panel rounded-2xl border border-slate-200 bg-white">
        @php
            $baseFilters = request()->only(['search', 'location', 'per_page']);
        @endphp
        <div class="ops-table-title"><h2 class="font-bold">{{ __('operations_ui.batches') }}</h2><p>{{ $batches->total() }} {{ __('operations_ui.matching') }}</p></div>
        <div class="ops-tabs p-3" aria-label="{{ __('inventory_ui.batch_list') }}">
            @foreach([
                ['', '', '', 'inventory_ui.all_batches'],
                ['', 'near', '', 'inventory_ui.near_expiry'],
                ['', 'expired', '', 'inventory_ui.expired'],
                ['quarantined', '', '', 'inventory_ui.quarantined'],
                ['', '', 'blocked', 'inventory_ui.not_sellable'],
                ['', '', 'low_batch', 'operations_ui.low_batches'],
            ] as [$tabStatus, $tabExpiry, $tabEligibility, $tabLabel])
                <a href="{{ route('pharmacy.inventory.index', array_merge($baseFilters, ['status' => $tabStatus, 'expiry' => $tabExpiry, 'eligibility' => $tabEligibility])) }}" aria-current="{{ $status === $tabStatus && $expiry === $tabExpiry && $eligibility === $tabEligibility ? 'true' : 'false' }}">{{ __($tabLabel) }}</a>
            @endforeach
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-[1050px] w-full text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500">
                    <tr><th class="px-4 py-3 text-start">Medicine</th><th class="px-4 py-3 text-start">Batch</th><th class="px-4 py-3 text-start">Location</th><th class="px-4 py-3 text-start">Expiry</th><th class="px-4 py-3 text-start">Status</th><th class="px-4 py-3 text-start">Sale eligibility</th><th class="px-4 py-3 text-end">Available</th>@if($totals !== null)<th class="px-4 py-3 text-end">Cost</th>@endif<th class="px-4 py-3 text-end">{{ __('inventory_ui.actions') }}</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                @forelse ($batches as $batch)
                    @php
                        $expired = $batch->expires_at?->isBefore(today()) ?? false;
                        $near = $batch->expires_at && ! $expired && $batch->expires_at->lte(today()->addDays((int) $policy['near_expiry_days']));
                        $low = (float) $batch->available_quantity <= (float) $policy['low_stock_threshold'];
                        $sellable = $batch->status === 'active' && ! $expired && (float) $batch->available_quantity > 0 && $batch->sale_price !== null && $batch->medicine->is_active;
                    @endphp
                    <tr>
                        <td class="px-4 py-3"><a href="{{ route('pharmacy.inventory.show', $batch) }}" class="font-semibold text-teal-700">{{ $batch->medicine->brand_name }}</a><p class="text-xs text-slate-500">{{ $batch->medicine->generic_name }} {{ $batch->medicine->strength }}</p></td>
                        <td class="px-4 py-3">{{ $batch->batch_number ?: 'Unbatched' }}</td>
                        <td class="px-4 py-3">{{ $batch->location->branch->name }} · {{ $batch->location->name }}</td>
                        <td class="px-4 py-3"><span class="{{ $expired ? 'font-bold text-red-700' : ($near ? 'font-semibold text-amber-700' : '') }}">{{ $batch->expires_at?->toDateString() ?? '—' }}</span></td>
                        <td class="px-4 py-3">{{ str($batch->status)->headline() }}</td>
                        <td class="px-4 py-3"><span class="ops-badge" data-tone="{{ $sellable ? 'green' : 'red' }}">{{ $sellable ? 'FEFO eligible' : ($expired ? 'Expired' : ($batch->status !== 'active' ? str($batch->status)->headline() : ($batch->sale_price === null ? __('operations_ui.no_price') : ($batch->medicine->is_active ? 'No available stock' : 'Inactive')))) }}</span></td>
                        <td class="px-4 py-3 text-end"><span class="{{ $low ? 'font-bold text-amber-700' : 'font-semibold' }}">{{ $batch->available_quantity }}</span></td>
                        @if($totals !== null)<td class="px-4 py-3 text-end">{{ $batch->purchase_cost }}</td>@endif
                        <td class="px-4 py-3 text-end"><a class="ops-action" href="{{ route('pharmacy.inventory.show', $batch) }}">{{ __('inventory_ui.manage_batch') }}</a></td>
                    </tr>
                @empty
                    <tr><td colspan="{{ $totals !== null ? 9 : 8 }}" class="px-4 py-10 text-center text-slate-500">No inventory batches found. Post a goods receipt to inventory to create stock.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if ($batches->hasPages())<div class="border-t border-slate-100 px-4 py-3">{{ $batches->links() }}</div>@endif
    </div>
</div>
@endsection
