@extends('layouts.pharmacy')

@section('title', __('inventory_ui.title').' — '.__('pharmacy.product'))

@section('content')
@php
    $stockCost = (float) ($totals->stock_cost ?? 0);
    $sellableCost = (float) ($totals->sellable_cost ?? 0);
    $sellableValue = (float) ($totals->sellable_value ?? 0);
    $potentialProfit = $sellableValue - $sellableCost;
    $quantity = (float) ($totals->quantity ?? 0);
    $hasFilters = $search !== '' || $status !== '' || $expiry !== '' || $location !== '' || $eligibility !== '';
    $canOpenStock = !auth()->user()->branch_access_restricted && auth()->user()->hasPermission('inventory.adjust');
@endphp
<div class="inv-desktop" data-inventory-design="desktop-20261024">
    <header class="inv-heading">
        <div>
            <p class="inv-eyebrow">{{ __('inventory_ui.eyebrow') }}</p>
            <h1>{{ __('inventory_ui.title') }}</h1>
            <p class="inv-subtitle">{{ __('inventory_ui.subtitle') }}</p>
        </div>
        <a href="{{ route('pharmacy.inventory.locations') }}" class="inv-locations-link" title="{{ __('inventory_ui.manage_locations') }}">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m3 7 9-4 9 4-9 4zM3 7v10l9 4 9-4V7M12 11v10"/></svg>
            <span>{{ __('inventory_ui.manage_locations') }}</span>
        </a>
    </header>

    <section class="inv-kpis" aria-label="{{ __('inventory_ui.stock_summary') }}">
        <article class="inv-kpi inv-kpi-cost">
            <div class="inv-kpi-head"><span>{{ __('inventory_ui.total_cost') }}</span><span class="inv-kpi-tag">AFN</span></div>
            <strong class="inv-kpi-number">{{ number_format($stockCost, 2) }} <small>AFN</small></strong>
            <p>{{ number_format((int) ($totals->on_hand_batches ?? 0)) }} {{ __('inventory_ui.on_hand_batches') }}</p>
        </article>
        <article class="inv-kpi inv-kpi-value">
            <div class="inv-kpi-head"><span>{{ __('inventory_ui.selling_value') }}</span><span class="inv-kpi-tag">AFN</span></div>
            <strong class="inv-kpi-number">{{ number_format($sellableValue, 2) }} <small>AFN</small></strong>
            <p>{{ number_format((int) ($totals->sellable_batches ?? 0)) }} {{ __('inventory_ui.sellable_batches') }}</p>
        </article>
        <article class="inv-kpi inv-kpi-profit">
            <div class="inv-kpi-head"><span>{{ __('inventory_ui.potential_profit') }}</span><span class="inv-kpi-tag">AFN</span></div>
            <strong class="inv-kpi-number">{{ number_format($potentialProfit, 2) }} <small>AFN</small></strong>
            <p>{{ __('inventory_ui.profit_explanation') }}</p>
        </article>
        <article class="inv-kpi inv-kpi-quantity">
            <div class="inv-kpi-head"><span>{{ __('inventory_ui.available_quantity') }}</span><span class="inv-kpi-tag">QTY</span></div>
            <strong class="inv-kpi-number">{{ number_format($quantity, $quantity == floor($quantity) ? 0 : 2) }}</strong>
            <p>{{ __('inventory_ui.total_units') }}</p>
        </article>
    </section>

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

    @if($errors->any())
        <div class="inv-errors" role="alert"><strong>{{ __('inventory_ui.error_title') }}</strong>
            <ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </div>
    @endif

    <section class="inv-table-panel" aria-label="{{ __('inventory_ui.batch_list') }}">
        <div class="inv-toolbar">
            <form method="GET" action="{{ route('pharmacy.inventory.index') }}" id="inventory-filter-form" class="inv-filters">
                <label class="inv-search" style="display:flex;align-items:center;position:relative;min-width:0;width:100%;box-sizing:border-box;overflow:hidden;">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/></svg>
                    <input name="search" value="{{ $search }}" type="search" autocomplete="off" aria-label="{{ __('inventory_ui.search_label') }}" placeholder="{{ __('inventory_ui.search_placeholder') }}" style="flex:1 1 auto;min-width:0;width:100%;box-sizing:border-box;border:0;outline:0;box-shadow:none;">
                </label>
                <select name="status" aria-label="{{ __('inventory_ui.status') }}">
                    <option value="">{{ __('inventory_ui.all_statuses') }}</option>
                    @foreach(['active','depleted','quarantined','recalled','damaged'] as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ __('pharmacy_review.'.$option) }}</option>
                    @endforeach
                </select>
                <select name="expiry" aria-label="{{ __('inventory_ui.expiry') }}">
                    <option value="">{{ __('inventory_ui.all_expiry') }}</option>
                    <option value="expired" @selected($expiry === 'expired')>{{ __('inventory_ui.expired') }}</option>
                    <option value="near" @selected($expiry === 'near')>{{ __('inventory_ui.near_expiry') }}</option>
                    <option value="no_expiry" @selected($expiry === 'no_expiry')>{{ __('inventory_ui.no_expiry') }}</option>
                </select>
                <select name="location" aria-label="{{ __('inventory_ui.location') }}">
                    <option value="">{{ __('inventory_ui.all_locations') }}</option>
                    @foreach($locations as $item)
                        <option value="{{ $item->id }}" @selected($location === $item->id)>{{ $item->branch->name }} · {{ $item->name }}</option>
                    @endforeach
                </select>
                <input type="hidden" name="eligibility" value="{{ $eligibility }}">
                <input type="hidden" name="per_page" value="{{ $perPage }}">
                <button class="inv-btn inv-btn-search" type="submit">{{ __('inventory_ui.search') }}</button>
            </form>

            @if($canOpenStock)
            <div class="inv-export-actions" style="display:contents;">
                <a class="inv-btn inv-btn-outline" href="{{ route('pharmacy.inventory.export', ['type' => 'low_stock']) }}">Export low stock</a>
                <a class="inv-btn inv-btn-outline" href="{{ route('pharmacy.inventory.export', ['type' => 'expired']) }}">Export expired</a>
                <a class="inv-btn inv-btn-outline" href="{{ route('pharmacy.inventory.export', ['type' => 'filtered']) }}">Export filtered inventory</a>
            </div>
                <a class="inv-btn inv-btn-outline" href="{{ route('pharmacy.inventory.opening-stock.template') }}">{{ __('inventory_ui.csv_template') }}</a>
                <form class="inv-import" method="POST" action="{{ route('pharmacy.inventory.opening-stock.import') }}" enctype="multipart/form-data">
                    @csrf
                    <label class="inv-btn inv-btn-outline inv-file-trigger" for="inv-import-file">{{ __('inventory_ui.import_csv') }}</label>
                    <input id="inv-import-file" type="file" name="file" accept=".csv,text/csv" class="sr-only" aria-label="{{ __('inventory_ui.import_csv') }}" onchange="if(this.files.length && confirm(@js(__('inventory_ui.confirm_import')))) this.form.requestSubmit()">
                </form>
                <div x-data="{open: @js($errors->any() && ! $errors->has('file'))}" class="inv-opening">
                    <button type="button" class="inv-btn inv-btn-primary" @click="open=true"><span aria-hidden="true">＋</span> {{ __('inventory_ui.opening_stock') }}</button>
                    <template x-teleport="body">
                        <div x-cloak x-show="open" x-transition.opacity class="inv-modal-overlay" @keydown.escape.window="open=false" @click.self="open=false">
                            <section role="dialog" aria-modal="true" aria-labelledby="inv-modal-title" class="inv-modal">
                                <div class="inv-modal-header"><div><h2 id="inv-modal-title">{{ __('inventory_ui.opening_stock') }}</h2><p>{{ __('inventory_ui.opening_description') }}</p></div><button type="button" class="inv-modal-close" @click="open=false" aria-label="{{ __('inventory_ui.close') }}">×</button></div>
                                <form method="POST" action="{{ route('pharmacy.inventory.opening-stock.store') }}" class="inv-modal-form" onsubmit="return confirm(@js(__('inventory_ui.confirm_opening')))">
                                    @csrf
                                    <label>{{ __('inventory_ui.medicine') }} <span>*</span><select name="medicine_id" required><option value="">{{ __('inventory_ui.choose_medicine') }}</option>@foreach($medicines as $medicine)<option value="{{ $medicine->id }}" @selected(old('medicine_id') === $medicine->id)>{{ $medicine->brand_name }} ({{ $medicine->medicine_code }})</option>@endforeach</select></label>
                                    <label>{{ __('inventory_ui.location') }} <span>*</span><select name="stock_location_id" required><option value="">{{ __('inventory_ui.choose_location') }}</option>@foreach($locations as $item)<option value="{{ $item->id }}" @selected(old('stock_location_id') === $item->id)>{{ $item->branch->name }} · {{ $item->name }}</option>@endforeach</select></label>
                                    <label>{{ __('inventory_ui.batch') }} <span>*</span><input name="batch_number" maxlength="120" required value="{{ old('batch_number') }}" placeholder="LOT-2026-001"></label>
                                    <label>{{ __('inventory_ui.expiry') }}<input name="expires_at" type="date" value="{{ old('expires_at') }}"></label>
                                    <label>{{ __('inventory_ui.available') }} <span>*</span><input name="quantity" type="number" step="0.0001" min="0.0001" required value="{{ old('quantity') }}" placeholder="0"></label>
                                    <label>{{ __('inventory_ui.unit_cost') }} (AFN) <span>*</span><input name="purchase_cost" type="number" step="0.0001" min="0" required value="{{ old('purchase_cost') }}" placeholder="0.00"></label>
                                    <label>{{ __('inventory_ui.unit_price') }} (AFN)<input name="sale_price" type="number" step="0.0001" min="0" value="{{ old('sale_price') }}" placeholder="0.00"></label>
                                    <p class="inv-modal-note">{{ __('inventory_ui.audit_note') }}</p>
                                    <div class="inv-modal-actions"><button type="button" class="inv-btn inv-btn-outline" @click="open=false">{{ __('inventory_ui.cancel') }}</button><button class="inv-btn inv-btn-primary" type="submit">{{ __('inventory_ui.save_opening') }}</button></div>
                                </form>
                            </section>
                        </div>
                    </template>
                </div>
            @endif
        </div>

        <div class="inv-quickbar">
            <span>{{ number_format($batches->total()) }} {{ __('inventory_ui.matching_batches') }}</span>
            <div class="inv-quicklinks">
                @foreach([
                    ['', '', __('inventory_ui.all_batches')],
                    ['expiry', 'near', __('inventory_ui.near_expiry')],
                    ['expiry', 'expired', __('inventory_ui.expired')],
                    ['status', 'quarantined', __('inventory_ui.quarantined')],
                    ['eligibility', 'blocked', __('inventory_ui.not_sellable')],
                    ['eligibility', 'low_stock', 'Low stock'],
                ] as [$key, $value, $label])
                    <a class="{{ ($key === '' && ! $hasFilters) || ($key !== '' && request()->query($key) === $value) ? 'active' : '' }}" href="{{ $key === '' ? route('pharmacy.inventory.index') : route('pharmacy.inventory.index', array_merge(request()->except(['page','status','expiry','eligibility']), [$key => $value])) }}">{{ $label }}</a>
                @endforeach
                @if($hasFilters)<a class="inv-reset" href="{{ route('pharmacy.inventory.index') }}">{{ __('inventory_ui.clear') }}</a>@endif
            </div>
        </div>

        <div x-data="{ advanced: false }">
            <div class="inv-advanced-toggle">
                <button type="button" @click="advanced=!advanced" :aria-expanded="advanced.toString()" aria-controls="inventory-batches-table"
                    x-text="advanced?@js(__('inventory_ui.hide_advanced')):@js(__('inventory_ui.show_advanced'))">{{ __('inventory_ui.show_advanced') }}</button>
            </div>
        <div class="inv-scroll" :data-advanced="advanced?'yes':'no'" tabindex="0" aria-label="{{ __('inventory_ui.scroll_table') }}">
            <table id="inventory-batches-table" class="inv-table">
                <thead><tr>
                    <th>{{ __('inventory_ui.medicine') }}</th><th x-show="advanced" x-cloak>{{ __('inventory_ui.code') }}</th><th>{{ __('inventory_ui.batch') }}</th>
                    <th x-show="advanced" x-cloak>{{ __('inventory_ui.location') }}</th><th class="inv-numeric">{{ __('inventory_ui.available') }}</th>
                    <th>{{ __('inventory_ui.expiry') }}</th><th>{{ __('inventory_ui.status') }}</th>
                    <th x-show="advanced" x-cloak class="inv-numeric">{{ __('inventory_ui.cost') }}</th><th x-show="advanced" x-cloak class="inv-numeric">{{ __('inventory_ui.price') }}</th>
                    <th class="inv-action-th">{{ __('inventory_ui.actions') }}</th>
                </tr></thead>
                <tbody>
                    @forelse($batches as $batch)
                        @php
                            $expired = $batch->expires_at?->isBefore(today()) ?? false;
                            $near = $batch->expires_at && !$expired && $batch->expires_at->lte(today()->addDays((int) $policy['near_expiry_days']));
                            $sellable = $batch->status === 'active' && !$expired && (float) $batch->available_quantity > 0;
                        @endphp
                        <tr>
                            <td class="inv-medicine"><a href="{{ route('pharmacy.inventory.show', $batch) }}">{{ $batch->medicine->brand_name }}</a><small>{{ $batch->medicine->generic_name }}{{ $batch->medicine->strength ? ' · '.$batch->medicine->strength : '' }}</small></td>
                            <td x-show="advanced" x-cloak class="inv-code">{{ $batch->medicine->medicine_code ?: '—' }}</td>
                            <td class="inv-code">{{ $batch->batch_number ?: '—' }}</td>
                            <td x-show="advanced" x-cloak>{{ $batch->location->name }}</td>
                            <td class="inv-numeric">{{ number_format((float) $batch->available_quantity, (float) $batch->available_quantity == floor((float) $batch->available_quantity) ? 0 : 2) }}</td>
                            <td class="{{ $expired ? 'inv-expired' : ($near ? 'inv-near' : '') }}">{{ $batch->expires_at?->toDateString() ?? '—' }}</td>
                            <td><span class="inv-status {{ $sellable ? 'inv-status-active' : ($expired ? 'inv-status-expired' : 'inv-status-'.$batch->status) }}"><span aria-hidden="true">{{ $expired || $batch->status === 'recalled' ? '⛔' : (in_array($batch->status, ['quarantined','damaged'], true) ? '⚠' : '') }}</span> {{ $expired ? __('pharmacy_review.expired') : __('pharmacy_review.'.$batch->status) }}</span></td>
                            <td x-show="advanced" x-cloak class="inv-numeric">{{ number_format((float) $batch->purchase_cost, 4) }}</td>
                            <td x-show="advanced" x-cloak class="inv-numeric">{{ $batch->sale_price === null ? '—' : number_format((float) $batch->sale_price, 4) }}</td>
                            <td class="inv-action-cell"><a href="{{ route('pharmacy.inventory.show', $batch) }}" title="{{ __('inventory_ui.manage_batch') }}" aria-label="{{ __('inventory_ui.manage_batch') }}: {{ $batch->medicine->brand_name }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 20 4.3-.9L19 8.4 15.6 5 4.9 15.7 4 20ZM13.8 6.8l3.4 3.4"/></svg></a></td>
                        </tr>
                    @empty
                        <tr><td :colspan="advanced ? 10 : 6" class="inv-empty">{{ __('inventory_ui.no_batches') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        </div>

        <footer class="inv-footer">
            <div class="inv-page-summary">
                {{ __('inventory_ui.showing') }} {{ $batches->total() ? $batches->firstItem() : 0 }}–{{ $batches->lastItem() ?? 0 }} {{ __('inventory_ui.of') }} {{ number_format($batches->total()) }} {{ __('inventory_ui.batches') }}
                <form method="GET" action="{{ route('pharmacy.inventory.index') }}" class="inv-per-page">
                    @foreach(request()->except(['page','per_page']) as $key => $value)
                        @if(is_scalar($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
                    @endforeach
                    <label for="inv-per-page">{{ __('inventory_ui.rows') }}:</label>
                    <select name="per_page" id="inv-per-page" onchange="this.form.submit()">
                        @foreach([15,25,50,100] as $size)<option value="{{ $size }}" @selected($perPage === $size)>{{ $size }}</option>@endforeach
                    </select>
                </form>
            </div>
            @if($batches->hasPages())
                <nav class="inv-pagination" aria-label="{{ __('inventory_ui.pagination') }}">
                    @if($batches->onFirstPage())<span class="disabled">{{ __('inventory_ui.previous') }}</span>@else<a href="{{ $batches->previousPageUrl() }}">{{ __('inventory_ui.previous') }}</a>@endif
                    @for($page = max(1, $batches->currentPage() - 2); $page <= min($batches->lastPage(), max(5, $batches->currentPage() + 2)); $page++)
                        <a href="{{ $batches->url($page) }}" class="{{ $page === $batches->currentPage() ? 'active' : '' }}" @if($page === $batches->currentPage()) aria-current="page" @endif>{{ $page }}</a>
                    @endfor
                    @if($batches->hasMorePages())<a href="{{ $batches->nextPageUrl() }}">{{ __('inventory_ui.next') }}</a>@else<span class="disabled">{{ __('inventory_ui.next') }}</span>@endif
                </nav>
            @endif
        </footer>
    </section>
    <p class="inv-bottom-note">{{ number_format($batches->total()) }} {{ __('inventory_ui.loaded_batches') }}</p>
</div>
@endsection
