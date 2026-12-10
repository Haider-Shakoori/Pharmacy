@extends('layouts.pharmacy')

@section('title', 'Inventory — '.__('pharmacy.product'))

@section('content')
<div class="mx-auto max-w-7xl space-y-5">
    <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-end">
        <div>
            <p class="text-sm font-semibold text-blue-700">Batch-aware stock</p>
            <h1 class="mt-1 text-3xl font-bold tracking-tight">Inventory</h1>
            <p class="mt-1 text-sm text-slate-500">Batch stock, expiry, location and sales eligibility. Only active, unexpired batches with available quantity are eligible for normal FEFO allocation.</p>
        </div>
        @if(auth()->user()->branch_access_mode === 'all')<a href="{{ route('pharmacy.inventory.locations') }}" class="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-bold">Branches & locations</a>@endif
    </div>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div class="rounded-2xl border border-slate-200 bg-white p-4"><p class="text-xs font-semibold uppercase text-slate-500">Low-stock policy</p><p class="mt-2 text-xl font-bold">{{ $policy['low_stock_threshold'] }}</p></div>
        <div class="rounded-2xl border border-slate-200 bg-white p-4"><p class="text-xs font-semibold uppercase text-slate-500">Near-expiry window</p><p class="mt-2 text-xl font-bold">{{ $policy['near_expiry_days'] }} days</p></div>
        <div class="rounded-2xl border border-slate-200 bg-white p-4"><p class="text-xs font-semibold uppercase text-slate-500">FEFO</p><p class="mt-2 text-xl font-bold">{{ $policy['fefo_enabled'] ? 'Enabled' : 'Disabled' }}</p></div>
        <div class="rounded-2xl border border-slate-200 bg-white p-4"><p class="text-xs font-semibold uppercase text-slate-500">Expired sales</p><p class="mt-2 text-xl font-bold">{{ $policy['block_expired_sales'] ? 'Blocked' : 'Policy review' }}</p></div>
    </div>

    @if(auth()->user()->hasPermission('inventory.adjust') && auth()->user()->hasPermission('accounting.manage'))
        <section class="rounded-2xl border border-slate-200 bg-white p-4" x-data="{ location: @js($location ?: ($locations->first()?->id ?? '')) }">
            <h2 class="font-bold">{{ __('inventory_import.title') }}</h2>
            <p class="mt-1 text-sm text-slate-500">{{ __('inventory_import.help') }}</p>
            <form method="GET" action="{{ route('pharmacy.inventory.import-template') }}" class="mt-3 flex flex-wrap items-center gap-3">
                <select name="stock_location_id" x-model="location" required class="rounded-xl border border-slate-300 px-3 py-2 text-sm">
                    @foreach($locations as $item)<option value="{{ $item->id }}">{{ $item->branch->name }} · {{ $item->name }}</option>@endforeach
                </select>
                <button :disabled="!location" class="rounded-xl border border-slate-300 px-4 py-2 text-sm font-bold disabled:opacity-50">{{ __('catalog_import.download') }}</button>
            </form>
            <form method="POST" action="{{ route('pharmacy.inventory.import') }}" enctype="multipart/form-data" class="mt-4 flex flex-wrap items-center gap-3">
                @csrf
                <input type="hidden" name="stock_location_id" :value="location">
                <input type="file" name="csv" accept=".csv,text/csv" required class="max-w-full text-sm">
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="confirm_add_stock" value="1" required>{{ __('inventory_import.confirm') }}</label>
                <button :disabled="!location" class="rounded-xl bg-teal-700 px-4 py-2 text-sm font-bold text-white disabled:opacity-50">{{ __('catalog_import.upload') }}</button>
            </form>
            @if($errors->has('csv'))
                <div role="alert" class="mt-3 rounded-xl bg-red-50 p-3 text-sm text-red-800">@foreach($errors->get('csv') as $message)<p>{{ $message }}</p>@endforeach</div>
            @endif
        </section>
    @endif

    @if($totals !== null)
        <div class="grid gap-3 sm:grid-cols-2">
            <div class="rounded-2xl border border-slate-200 bg-white p-4"><p class="text-sm text-slate-500">{{ __('inventory_import.stock_cost') }}</p><p class="text-xl font-bold">{{ number_format((float) $totals->stock_cost, 2) }} AFN</p></div>
            <div class="rounded-2xl border border-slate-200 bg-white p-4"><p class="text-sm text-slate-500">{{ __('inventory_import.stock_quantity') }}</p><p class="text-xl font-bold">{{ number_format((float) $totals->quantity, 2) }}</p></div>
        </div>
    @endif
    <div class="flex flex-wrap gap-2">
        @foreach(['filtered', 'expired', 'low_stock'] as $type)
            <a class="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-bold" href="{{ route('pharmacy.inventory.export', array_merge(request()->only(['search','status','expiry','location','eligibility']), ['type' => $type])) }}">{{ __('inventory_import.export_'.$type) }}</a>
        @endforeach
    </div>

    <form method="GET" class="grid gap-3 rounded-2xl border border-slate-200 bg-white p-4 lg:grid-cols-[minmax(0,1fr)_150px_150px_170px_150px_auto]">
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
        </select>
        <select name="per_page" aria-label="{{ __('inventory_import.page_size') }}" class="rounded-xl border border-slate-300 px-3 py-2.5 text-sm">
            @foreach([15,25,50,100] as $size)<option value="{{ $size }}" @selected($perPage === $size)>{{ $size }}</option>@endforeach
        </select>
        <button class="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-bold text-white">Filter</button>
        <a href="{{ route('pharmacy.inventory.index') }}" class="self-center text-center text-sm font-semibold text-blue-700 lg:col-span-full lg:justify-self-end">Clear filters</a>
    </form>

    <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white">
        <div class="overflow-x-auto">
            <table class="min-w-[1050px] w-full text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500">
                    <tr><th class="px-4 py-3 text-start">Medicine</th><th class="px-4 py-3 text-start">Batch</th><th class="px-4 py-3 text-start">Location</th><th class="px-4 py-3 text-start">Expiry</th><th class="px-4 py-3 text-start">Status</th><th class="px-4 py-3 text-start">Sale eligibility</th><th class="px-4 py-3 text-end">Available</th><th class="px-4 py-3 text-end">Cost</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                @forelse ($batches as $batch)
                    @php
                        $expired = $batch->expires_at?->isBefore(today()) ?? false;
                        $near = $batch->expires_at && ! $expired && $batch->expires_at->lte(today()->addDays((int) $policy['near_expiry_days']));
                        $low = (float) $batch->available_quantity <= (float) $policy['low_stock_threshold'];
                        $sellable = $batch->status === 'active' && ! $expired && (float) $batch->available_quantity > 0;
                    @endphp
                    <tr>
                        <td class="px-4 py-3"><a href="{{ route('pharmacy.inventory.show', $batch) }}" class="font-semibold text-teal-700">{{ $batch->medicine->brand_name }}</a><p class="text-xs text-slate-500">{{ $batch->medicine->generic_name }} {{ $batch->medicine->strength }}</p></td>
                        <td class="px-4 py-3">{{ $batch->batch_number ?: 'Unbatched' }}</td>
                        <td class="px-4 py-3">{{ $batch->location->branch->name }} · {{ $batch->location->name }}</td>
                        <td class="px-4 py-3"><span class="{{ $expired ? 'font-bold text-red-700' : ($near ? 'font-semibold text-amber-700' : '') }}">{{ $batch->expires_at?->toDateString() ?? '—' }}</span></td>
                        <td class="px-4 py-3">{{ str($batch->status)->headline() }}</td>
                        <td class="px-4 py-3"><span class="rounded-full px-2.5 py-1 text-xs font-bold {{ $sellable ? 'bg-emerald-50 text-emerald-800' : 'bg-red-50 text-red-800' }}">{{ $sellable ? 'FEFO eligible' : ($expired ? 'Expired' : ($batch->status !== 'active' ? str($batch->status)->headline() : 'No available stock')) }}</span></td>
                        <td class="px-4 py-3 text-end"><span class="{{ $low ? 'font-bold text-amber-700' : 'font-semibold' }}">{{ $batch->available_quantity }}</span></td>
                        <td class="px-4 py-3 text-end">{{ $batch->purchase_cost }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="px-4 py-10 text-center text-slate-500">No inventory batches found. Post a goods receipt to inventory to create stock.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if ($batches->hasPages())<div class="border-t border-slate-100 px-4 py-3">{{ $batches->links() }}</div>@endif
    </div>
</div>
@endsection
