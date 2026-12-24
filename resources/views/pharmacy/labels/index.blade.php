@extends('layouts.pharmacy')
@section('title', __('labels.page_title'))
@section('operations_ui', '1')
@section('content')
<section class="dt-ops space-y-5">
    <header class="ops-heading">
        <div><p class="text-sm font-semibold text-blue-700">{{ __('labels.inventory') }}</p><h1 class="mt-1 text-3xl font-bold">{{ __('labels.page_title') }}</h1><p class="mt-1 text-sm text-slate-600">{{ __('labels.choose_print') }}</p></div>
        <a class="ops-primary" href="{{ route('pharmacy.labels.designer') }}">{{ __('labels.create_design') }}</a>
    </header>
    <form method="GET" class="ops-panel ops-filter bg-white">
        <input type="hidden" name="design" value="{{ is_string(request('design')) ? request('design') : '' }}">
        <input class="rounded-xl border border-slate-300 px-4 py-3" name="search" value="{{ $search }}" aria-label="{{ __('labels.search_placeholder') }}" placeholder="{{ __('labels.search_placeholder') }}">
        <button class="ops-primary">{{ __('labels.search') }}</button>
    </form>
    <form action="{{ route('pharmacy.labels.print') }}" method="POST" target="_blank"
        x-data="{ selected: [], all: @js($medicines->pluck('id')->map(fn ($id) => (string) $id)->values()->all()) }"
        onsubmit="this.elements.ids.value=Array.from(this.querySelectorAll('input[type=checkbox]:checked'),e=>e.value).join(',');return !!this.elements.ids.value"
        class="ops-panel space-y-4 bg-white p-5">
        @csrf
        <input type="hidden" name="ids">
        <label class="block text-sm font-semibold">{{ __('labels.label_design') }}
            <select required name="design" class="mt-1 w-full rounded-xl border border-slate-300 px-4 py-3 font-normal">
                <option value="">{{ __('labels.choose_design') }}</option>
                @foreach($designs as $id=>$design)<option value="{{ $id }}" @selected(request('design')==$id)>{{ $design['name'] }}</option>@endforeach
            </select>
        </label>
        <div class="flex flex-wrap items-center justify-between gap-2 border-b pb-3">
            <h2 class="font-bold">{{ __('operations_ui.medicines') }} <span class="ops-badge">{{ $medicines->count() }}</span></h2>
            <button type="button" x-cloak class="ops-secondary" @click="selected = selected.length === all.length ? [] : [...all]" :disabled="!all.length">
                <span x-show="selected.length !== all.length">{{ __('operations_ui.select_all') }}</span>
                <span x-show="selected.length === all.length">{{ __('operations_ui.clear_selection') }}</span>
            </button>
        </div>
        <div class="ops-label-grid">
            @forelse($medicines as $medicine)
                <label class="ops-label-card"><input type="checkbox" value="{{ $medicine->id }}" x-model="selected"><span><span class="block font-semibold">{{ $medicine->brand_name }}</span><span class="text-xs text-slate-500">{{ $medicine->medicine_code }}</span></span></label>
            @empty
                <p class="ops-empty">{{ __('operations_ui.no_medicines') }}</p>
            @endforelse
        </div>
        <div class="ops-label-footer">
            <span x-cloak aria-live="polite"><strong x-text="selected.length">0</strong> {{ __('operations_ui.selected') }}</span>
            <button class="ops-primary" :disabled="selected.length === 0">{{ __('labels.print_selected') }}</button>
        </div>
    </form>
</section>
@endsection
