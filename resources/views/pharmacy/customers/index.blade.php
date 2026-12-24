@extends('layouts.pharmacy')
@section('title', 'Customers — '.__('pharmacy.product'))
@section('operations_ui', '1')
@section('content')
<div class="dt-ops mx-auto max-w-7xl space-y-5">
    <div class="ops-heading">
        <div><p class="text-sm font-semibold text-blue-700">Customer accounts</p><h1 class="text-3xl font-bold">Customers</h1><p class="mt-1 text-sm text-slate-500">Credit limits, outstanding balances and sales history.</p></div>
        @if(! $scoped)<a href="{{ route('pharmacy.customers.create') }}" class="ops-primary">Add customer</a>@endif
    </div>
    <section class="ops-kpis">
        <article class="ops-kpi"><p>{{ __('operations_ui.customers') }}</p><p>{{ $customers->total() }}</p><small>{{ __('operations_ui.matching') }}</small></article>
        <article class="ops-kpi" data-tone="green"><p>{{ __('operations_ui.active') }}</p><p>{{ $customers->getCollection()->where('is_active', true)->count() }}</p><small>{{ __('operations_ui.on_page') }}</small></article>
        <article class="ops-kpi" data-tone="amber"><p>{{ __('operations_ui.outstanding') }}</p><p>{{ number_format((float) $customers->getCollection()->sum('outstanding_credit'), 2) }} AFN</p><small>{{ __('operations_ui.on_page') }}</small></article>
    </section>
    <form method="GET" class="ops-filter ops-panel bg-white">
        <input name="search" value="{{ $search }}" aria-label="Search customers" placeholder="Search name, phone or email..." class="min-w-0 flex-1 rounded-xl border border-slate-300 px-3 py-2.5">
        <button class="ops-primary">Search</button><a href="{{ route('pharmacy.customers.index') }}" class="self-center text-sm font-semibold text-blue-700">Clear</a>
    </form>
    <div class="ops-table overflow-hidden ops-panel rounded-2xl border border-slate-200 bg-white">
        <div class="ops-table-title"><h2 class="font-bold">{{ __('operations_ui.customers') }}</h2><p>{{ $customers->total() }} {{ __('operations_ui.matching') }}</p></div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-4 py-3 text-start">Customer</th><th class="px-4 py-3 text-start">Sales</th><th class="px-4 py-3 text-end">Credit limit</th><th class="px-4 py-3 text-end">Outstanding</th><th class="px-4 py-3 text-end">Action</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                @forelse ($customers as $customer)
                    <tr>
                        <td class="px-4 py-3"><a class="font-semibold text-slate-900 hover:text-blue-700" href="{{ route('pharmacy.customers.show', $customer) }}">{{ $customer->name }}</a><p class="text-xs text-slate-500">{{ $customer->phone ?: 'No phone' }} · {{ $customer->is_active ? 'Active' : 'Inactive' }}</p></td>
                        <td class="px-4 py-3">{{ $customer->sales_count }}</td>
                        <td class="px-4 py-3 text-end">{{ number_format((float) $customer->credit_limit, 2) }} AFN</td>
                        <td class="px-4 py-3 text-end font-semibold {{ (float) ($customer->outstanding_credit ?? 0) > 0 ? 'text-amber-700' : 'text-slate-700' }}">{{ number_format((float) ($customer->outstanding_credit ?? 0), 2) }} AFN</td>
                        <td class="px-4 py-3 text-end"><div class="ops-actions"><a class="ops-action" href="{{ route('pharmacy.customers.show', $customer) }}">{{ __('operations_ui.history') }}</a>@if(! $scoped)<a class="ops-action" href="{{ route('pharmacy.customers.edit', $customer) }}">Edit</a>@endif <a class="ops-action" data-tone="green" href="{{ route('pharmacy.customers.statement', $customer) }}">{{ __('accounts.statement') }}</a> @if(auth()->user()->hasPermission('pos.sell'))<a class="ops-action" data-tone="green" href="{{ route('pharmacy.customers.show', $customer) }}#account-payment">{{ __('accounts.receive_payment') }}</a>@endif</div></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-4 py-10 text-center text-slate-500">No customers found.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if ($customers->hasPages())<div class="border-t border-slate-100 px-4 py-3">{{ $customers->links() }}</div>@endif
    </div>
</div>
@endsection
