@extends('layouts.pharmacy')
@section('title', __('branches.transfers'))
@section('content')
<div class="space-y-5">
    <h1 class="text-3xl font-bold">{{ __('branches.transfers') }}</h1>
    <p class="text-sm text-slate-500">{{ __('branches.transfer_help') }}</p>
    @if($errors->any())<div class="rounded-xl border border-red-200 bg-red-50 p-4 text-red-800">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    @if(auth()->user()->hasPermission('transfers.request'))
    <form method="POST" action="{{ route('pharmacy.transfers.store') }}" class="space-y-3 rounded-xl border bg-white p-4">
        @csrf
        <input type="hidden" name="action_key" value="{{ old('action_key', (string) \Illuminate\Support\Str::uuid()) }}">
        <h2 class="font-bold">{{ __('branches.request_transfer') }}</h2>
        <div class="grid gap-3 md:grid-cols-2">
        <label>{{ __('branches.source') }}<select name="source_location_id" required class="block w-full rounded-lg border p-2">@foreach($sources as $location)<option value="{{ $location->id }}">{{ $location->branch->name }} · {{ $location->name }}</option>@endforeach</select></label>
        <label>{{ __('branches.destination') }}<select name="destination_location_id" required class="block w-full rounded-lg border p-2">@foreach($destinations as $location)<option value="{{ $location->id }}">{{ $location->branch->name }} · {{ $location->name }}</option>@endforeach</select></label>
        <label>{{ __('branches.batch') }}<select name="lines[0][source_batch_id]" required class="block w-full rounded-lg border p-2">@foreach($batches as $batch)<option value="{{ $batch->id }}">{{ $batch->location->branch->name }} / {{ $batch->location->name }} · {{ $batch->medicine->brand_name }} · {{ $batch->batch_number }} ({{ $batch->available_quantity }})</option>@endforeach</select></label>
        <label>{{ __('branches.quantity') }}<input name="lines[0][quantity]" type="number" min="0.0001" step="0.0001" required class="block w-full rounded-lg border p-2"></label>
        </div>
        <label>{{ __('branches.notes') }}<textarea name="notes" maxlength="1000" class="block w-full rounded-lg border p-2"></textarea></label>
        <button class="rounded-xl bg-blue-700 px-4 py-2 text-white">{{ __('branches.request_transfer') }}</button>
    </form>
    @endif
    @foreach($transfers as $transfer)
    <article class="space-y-3 rounded-xl border bg-white p-4">
        <div class="flex flex-wrap justify-between gap-2"><strong>{{ $transfer->source->branch->name }} / {{ $transfer->source->name }} → {{ $transfer->destination->branch->name }} / {{ $transfer->destination->name }}</strong><span>{{ __('branches.transfer_status_'.$transfer->status) }}</span></div>
        <p class="text-xs text-slate-500">{{ $transfer->id }} · {{ $transfer->created_at }} · {{ $transfer->notes }}</p>
        <div class="flex flex-wrap gap-2">
        @foreach(['approve','cancel','dispatch'] as $action)
        @php($permission = $action === 'cancel' ? 'approve' : $action)
        @if(auth()->user()->hasPermission('transfers.'.$permission) && in_array($transfer->source_location_id,$sourceIds,true) && ($action === 'dispatch' || in_array($transfer->destination_location_id,$sourceIds,true)) && in_array($transfer->status, match($action){'approve'=>['requested'],'cancel'=>['requested','approved'],'dispatch'=>['approved']},true))
            <form method="POST" action="{{ route('pharmacy.transfers.transition', [$transfer->id,$action]) }}">@csrf<input type="hidden" name="action_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}"><button class="rounded-lg border px-3 py-2">{{ __('branches.action_'.$action) }}</button></form>
        @endif
        @endforeach
        </div>
        @foreach($transfer->lines as $line)
        @php($remaining = \Brick\Math\BigDecimal::of($line->quantity)->minus($line->received_quantity))
        <div class="rounded-lg bg-slate-50 p-3">
            <p>{{ __('branches.batch') }}: {{ $line->batch_snapshot['batch_number'] ?? $line->source_batch_id }}</p>
            <p>{{ __('branches.quantity') }}: {{ $line->quantity }} · {{ __('branches.received') }}: {{ $line->received_quantity }} · {{ __('branches.remaining') }}: {{ $remaining }}</p>
            @if(auth()->user()->hasPermission('transfers.receive') && in_array($transfer->destination_location_id,$sourceIds,true) && in_array($transfer->status,['in_transit','partially_received'],true) && $remaining->isPositive())
            <form method="POST" action="{{ route('pharmacy.transfers.transition', [$transfer->id,'receive']) }}" class="mt-2 flex flex-wrap items-end gap-2">@csrf
                <input type="hidden" name="action_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <input type="hidden" name="lines[0][line_id]" value="{{ $line->id }}">
                <label>{{ __('branches.receipt_quantity') }}<input type="number" min="0.0001" max="{{ $remaining }}" step="0.0001" name="lines[0][quantity]" required class="block rounded-lg border p-2"></label>
                <button class="rounded-xl bg-blue-700 px-4 py-2 text-white">{{ __('branches.action_receive') }}</button>
            </form>
            @endif
        </div>
        @endforeach
    </article>
    @endforeach
    {{ $transfers->links() }}
</div>
@endsection
