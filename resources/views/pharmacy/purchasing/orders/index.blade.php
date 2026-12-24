@extends('layouts.pharmacy')
@section('title', 'Purchase Orders — '.__('pharmacy.product'))
@section('operations_ui', '1')
@section('content')
<div class="dt-ops mx-auto max-w-7xl space-y-5">
    <div class="ops-heading">
        <div><p class="text-sm font-semibold text-blue-700">Purchasing</p><h1 class="text-3xl font-bold">Purchase orders</h1></div>
        @if (auth()->user()->hasPermission('purchases.manage'))<a href="{{ route('pharmacy.purchase-orders.create') }}" class="ops-primary">New purchase order</a>@endif
    </div>
    <section class="ops-kpis">
        <article class="ops-kpi"><p>{{ __('operations_ui.orders') }}</p><p>{{ $orders->total() }}</p><small>{{ __('operations_ui.matching') }}</small></article>
        <article class="ops-kpi" data-tone="amber"><p>{{ __('operations_ui.awaiting_receipt') }}</p><p>{{ $orders->getCollection()->whereIn('status', ['approved','partially_received'])->count() }}</p><small>{{ __('operations_ui.on_page') }}</small></article>
        <article class="ops-kpi" data-tone="green"><p>{{ __('operations_ui.received') }}</p><p>{{ $orders->getCollection()->where('status', 'received')->count() }}</p><small>{{ __('operations_ui.on_page') }}</small></article>
    </section>
    <form method="GET" class="ops-filter ops-panel bg-white">
        <input name="search" value="{{ $search }}" aria-label="Search purchase orders" placeholder="PO number or supplier" class="rounded-xl border border-slate-300 px-3 py-2.5">
        <select name="status" class="rounded-xl border border-slate-300 px-3 py-2.5">
            <option value="">All statuses</option>
            @foreach (['draft','submitted','approved','partially_received','received','closed','cancelled'] as $option)<option value="{{ $option }}" @selected($status === $option)>{{ str($option)->headline() }}</option>@endforeach
        </select>
        <button class="ops-primary">Filter</button>
        <a href="{{ route('pharmacy.purchase-orders.index') }}" class="self-center text-center text-sm font-semibold text-blue-700 sm:col-span-full sm:justify-self-end">Clear filters</a>
    </form>
    <div class="ops-table overflow-hidden ops-panel rounded-2xl border border-slate-200 bg-white">
        <div class="ops-table-title"><h2 class="font-bold">{{ __('operations_ui.orders') }}</h2><p>{{ $orders->total() }} {{ __('operations_ui.matching') }}</p></div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-4 py-3 text-start">PO</th><th class="px-4 py-3 text-start">Supplier</th><th class="px-4 py-3 text-start">Date</th><th class="px-4 py-3 text-start">Status</th><th class="px-4 py-3 text-end">Total</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                @forelse ($orders as $order)
                    <tr>
                        <td class="px-4 py-3"><a class="font-semibold text-blue-700" href="{{ route('pharmacy.purchase-orders.show', $order) }}">{{ $order->number }}</a></td>
                        <td class="px-4 py-3">{{ $order->supplier->name }}</td>
                        <td class="px-4 py-3">{{ $order->order_date->toDateString() }}</td>
                        <td class="px-4 py-3"><span class="ops-badge" data-tone="{{ in_array($order->status, ['received', 'closed'], true) ? 'green' : ($order->status === 'cancelled' ? 'red' : ($order->status === 'approved' ? 'blue' : 'amber')) }}">{{ str($order->status)->headline() }}</span></td>
                        <td class="px-4 py-3 text-end font-semibold">{{ number_format((float) $order->grand_total, 2) }} {{ $order->currency }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-4 py-10 text-center text-slate-500">No purchase orders found.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if ($orders->hasPages())<div class="border-t border-slate-100 px-4 py-3">{{ $orders->links() }}</div>@endif
    </div>
</div>
@endsection
