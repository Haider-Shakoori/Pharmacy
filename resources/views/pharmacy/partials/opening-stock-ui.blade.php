@php
    $openingLocation = old('stock_location_id', $location);
    if (!$locations->contains('id', $openingLocation)) {
        $openingLocation = $locations->count() === 1 ? $locations->first()->id : '';
    }
@endphp
<details class="ops-panel bg-white p-4" @if($errors->hasAny(['file','medicine_id','batch_number','quantity','purchase_cost','sale_price','expires_at'])) open @endif>
    <summary class="cursor-pointer font-bold">{{ __('inventory_ui.opening_stock') }}</summary>
    <p class="mt-2 text-sm text-slate-500">{{ __('inventory_ui.audit_note') }}</p>
    <form method="POST" action="{{ route('pharmacy.inventory.opening-stock.store') }}" class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @csrf
        <label class="text-sm font-semibold">{{ __('inventory_ui.medicine') }}<select name="medicine_id" required class="mt-1 w-full border p-2"><option value="">{{ __('inventory_ui.choose_medicine') }}</option>@foreach($openingMedicines as $item)<option value="{{ $item->id }}" @selected(old('medicine_id') === $item->id)>{{ $item->brand_name }} · {{ $item->strength }} · {{ $item->medicine_code }}</option>@endforeach</select></label>
        <label class="text-sm font-semibold">{{ __('inventory_ui.location') }}<select name="stock_location_id" required class="mt-1 w-full border p-2"><option value="">{{ __('inventory_ui.choose_location') }}</option>@foreach($locations as $item)<option value="{{ $item->id }}" @selected($openingLocation === $item->id)>{{ $item->branch->name }} · {{ $item->name }}</option>@endforeach</select></label>
        <label class="text-sm font-semibold">{{ __('inventory_ui.batch') }}<input name="batch_number" required maxlength="120" value="{{ old('batch_number') }}" class="mt-1 w-full border p-2"></label>
        <label class="text-sm font-semibold">{{ __('inventory_ui.expiry') }}<input name="expires_at" type="date" value="{{ old('expires_at') }}" class="mt-1 w-full border p-2"></label>
        @foreach(['quantity'=>['inventory_ui.available','0.0001'],'purchase_cost'=>['inventory_ui.unit_cost','0'],'sale_price'=>['inventory_ui.unit_price','0']] as $field => [$label,$min])
            <label class="text-sm font-semibold">{{ __($label) }}<input name="{{ $field }}" type="number" min="{{ $min }}" step="0.0001" max="999999999" @required($field !== 'sale_price') value="{{ old($field) }}" class="mt-1 w-full border p-2"></label>
        @endforeach
        <div class="flex items-end"><button class="ops-primary">{{ __('inventory_ui.save_opening') }}</button></div>
    </form>
    <div class="mt-5 border-t pt-4">
        <a class="ops-secondary" href="{{ route('pharmacy.inventory.opening-stock.template') }}">{{ __('inventory_ui.opening_stock') }} · {{ __('inventory_ui.csv_template') }}</a>
        <form method="POST" action="{{ route('pharmacy.inventory.opening-stock.import') }}" enctype="multipart/form-data" id="opening-stock-csv-upload" class="mt-3 flex flex-wrap items-end gap-3">
            @csrf
            <label class="text-sm font-semibold">{{ __('inventory_ui.location') }}<select name="stock_location_id" required class="mt-1 block w-full border p-2"><option value="">{{ __('inventory_ui.choose_location') }}</option>@foreach($locations as $item)<option value="{{ $item->id }}" @selected($openingLocation === $item->id)>{{ $item->branch->name }} · {{ $item->name }}</option>@endforeach</select></label>
            <label class="text-sm font-semibold">{{ __('inventory_ui.import_csv') }}<input type="file" name="file" accept=".csv,text/csv" required class="mt-1 block"></label>
            <button class="ops-primary">{{ __('inventory_ui.import_csv') }}</button>
        </form>
    </div>
    @if($errors->any())<div class="mt-3 rounded-xl bg-red-50 p-3 text-sm text-red-800" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
</details>
