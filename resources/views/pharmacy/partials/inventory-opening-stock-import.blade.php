@php
    $openingLocation = old('stock_location_id', $location);
    if (! $locations->contains('id', $openingLocation)) {
        $openingLocation = $locations->count() === 1 ? $locations->first()->id : '';
    }
@endphp
<div class="inv-import" x-data="{ open: @js($errors->has('file')) }">
    <button type="button" class="inv-btn inv-btn-outline" @click="open = true">{{ __('inventory_import.opening_csv') }}</button>
    <template x-teleport="body">
        <div x-cloak x-show="open" x-transition.opacity class="inv-modal-overlay" @keydown.escape.window="open = false" @click.self="open = false">
            <section role="dialog" aria-modal="true" aria-labelledby="opening-csv-title" class="inv-modal">
                <div class="inv-modal-header">
                    <div><h2 id="opening-csv-title">{{ __('inventory_import.opening_csv') }}</h2><p>{{ __('inventory_import.opening_csv_help') }}</p></div>
                    <button type="button" class="inv-modal-close" @click="open = false" aria-label="{{ __('inventory_ui.close') }}">×</button>
                </div>
                <form id="opening-stock-csv-upload" method="POST" action="{{ route('pharmacy.inventory.opening-stock.import') }}" enctype="multipart/form-data" class="inv-modal-form" onsubmit="return confirm(@js(__('inventory_ui.confirm_import')))">
                    @csrf
                    <label>{{ __('inventory_ui.location') }} <span>*</span>
                        <select name="stock_location_id" required>
                            <option value="">{{ __('inventory_ui.choose_location') }}</option>
                            @foreach($locations as $item)
                                <option value="{{ $item->id }}" @selected($openingLocation === $item->id)>{{ $item->branch->name }} · {{ $item->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>{{ __('inventory_import.opening_csv') }} <span>*</span><input type="file" name="file" accept=".csv,text/csv" required></label>
                    <p class="inv-modal-note">{{ __('inventory_import.opening_csv_help') }}</p>
                    @foreach($errors->get('file') as $message)<p role="alert" class="text-red-700 text-sm">{{ $message }}</p>@endforeach
                    <div class="inv-modal-actions">
                        <a class="inv-btn inv-btn-outline" href="{{ route('pharmacy.inventory.opening-stock.template') }}">{{ __('inventory_ui.csv_template') }}</a>
                        <button type="button" class="inv-btn inv-btn-outline" @click="open = false">{{ __('inventory_ui.cancel') }}</button>
                        <button type="submit" class="inv-btn inv-btn-primary">{{ __('catalog_import.upload') }}</button>
                    </div>
                </form>
            </section>
        </div>
    </template>
</div>
