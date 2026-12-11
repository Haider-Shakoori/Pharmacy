@php
    $importLocation = old('stock_location_id', $location);
    if (! $locations->contains('id', $importLocation)) {
        $importLocation = $locations->count() === 1 ? $locations->first()->id : '';
    }
@endphp
<section class="rounded-2xl border border-slate-200 bg-white p-4" data-stock-import>
    <h2 class="font-bold">{{ __('inventory_import.title') }}</h2>
    <p class="mt-1 text-sm text-slate-500">{{ __('inventory_import.help') }}</p>
    {{-- A native GET form works without JavaScript and never submits upload fields or CSRF tokens. --}}
    <form method="GET" action="{{ route('pharmacy.inventory.import-template') }}" class="mt-4 flex flex-wrap items-end gap-3" id="stock-csv-template" aria-label="{{ __('catalog_import.download') }}">
        <label class="flex flex-col gap-1 text-sm font-semibold" for="stock-csv-template-location">{{ __('inventory_ui.location') }}
            <select id="stock-csv-template-location" name="stock_location_id" required class="rounded-xl border border-slate-300 px-3 py-2 text-sm">
                <option value="">{{ __('inventory_ui.choose_location') }}</option>
                @foreach($locations as $item)
                    <option value="{{ $item->id }}" @selected($importLocation === $item->id)>{{ $item->branch->name }} · {{ $item->name }}</option>
                @endforeach
            </select>
        </label>
        <button type="submit" class="rounded-xl border border-slate-300 px-4 py-2 text-sm font-bold">{{ __('catalog_import.download') }}</button>
    </form>
    <form method="POST" action="{{ route('pharmacy.inventory.import') }}" enctype="multipart/form-data" class="mt-4 flex flex-wrap items-end gap-3" id="stock-csv-upload" aria-label="{{ __('catalog_import.upload') }}">
        @csrf
        <label class="flex flex-col gap-1 text-sm font-semibold" for="stock-csv-location">{{ __('inventory_ui.location') }}
            <select id="stock-csv-location" name="stock_location_id" required class="rounded-xl border border-slate-300 px-3 py-2 text-sm">
                <option value="">{{ __('inventory_ui.choose_location') }}</option>
                @foreach($locations as $item)
                    <option value="{{ $item->id }}" @selected($importLocation === $item->id)>{{ $item->branch->name }} · {{ $item->name }}</option>
                @endforeach
            </select>
        </label>
        <label class="flex flex-col gap-1 text-sm font-semibold">{{ __('catalog_import.upload') }}
            <input type="file" name="csv" accept=".csv,text/csv" required class="max-w-full text-sm">
        </label>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="confirm_add_stock" value="1" required>{{ __('inventory_import.confirm') }}</label>
        <button type="submit" class="rounded-xl bg-teal-700 px-4 py-2 text-sm font-bold text-white">{{ __('catalog_import.upload') }}</button>
    </form>
    @if($errors->hasAny(['csv','stock_location_id','confirm_add_stock']))
        <div role="alert" class="mt-3 rounded-xl bg-red-50 p-3 text-sm text-red-800">
            @foreach(['csv','stock_location_id','confirm_add_stock'] as $field)
                @foreach($errors->get($field) as $message)<p>{{ $message }}</p>@endforeach
            @endforeach
        </div>
    @endif
</section>
