@extends('layouts.pharmacy')
@section('title', __('branches.return_history'))
@section('content')
<div class="space-y-4">
    <h1 class="text-3xl font-bold">{{ __('branches.return_history') }}</h1>
    <div class="overflow-x-auto rounded-xl border bg-white p-4">
        @forelse($returns as $return)
            <div class="flex flex-wrap items-center justify-between gap-3 border-b py-3">
                <span>{{ $return->return_number }} · {{ $return->sale?->sale_number }} · {{ $return->business_date?->toDateString() }}</span>
                <span>{{ $return->reason }}</span>
                <strong>{{ $return->refund_total }} AFN</strong>
                @if(auth()->user()->hasPermission('pos.sell') && $return->sale)<a href="{{ route('pharmacy.pos.receipt', $return->sale) }}" class="text-blue-700 underline">{{ __('accounts.print') }}</a>@endif
            </div>
        @empty
            <p>{{ __('pharmacy.alerts.none') }}</p>
        @endforelse
        {{ $returns->links() }}
    </div>
</div>
@endsection
