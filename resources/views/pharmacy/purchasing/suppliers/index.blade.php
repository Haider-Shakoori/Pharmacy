@extends('layouts.pharmacy')
@section('title', 'Suppliers — '.__('pharmacy.product'))
@section('operations_ui', '1')
@section('content')
<div class="dt-ops mx-auto max-w-7xl space-y-5">
    <div class="ops-heading">
        <div><p class="text-sm font-semibold text-blue-700">Purchasing</p><h1 class="text-3xl font-bold">Suppliers</h1></div>
        @if(! $scoped)<a href="{{ route('pharmacy.suppliers.create') }}" class="ops-primary">Add supplier</a>@endif
    </div>
    <section class="ops-kpis">
        <article class="ops-kpi"><p>{{ __('operations_ui.suppliers') }}</p><p>{{ $suppliers->total() }}</p><small>{{ __('operations_ui.matching') }}</small></article>
        <article class="ops-kpi" data-tone="green"><p>{{ __('operations_ui.active') }}</p><p>{{ $suppliers->getCollection()->where('is_active', true)->count() }}</p><small>{{ __('operations_ui.on_page') }}</small></article>
        <article class="ops-kpi"><p>{{ __('operations_ui.orders') }}</p><p>{{ $suppliers->getCollection()->sum('purchase_orders_count') }}</p><small>{{ __('operations_ui.on_page') }}</small></article>
    </section>
    <form method="GET" class="ops-filter ops-panel bg-white">
        <input name="search" value="{{ $search }}" aria-label="Search suppliers" placeholder="Search supplier, code, phone..." class="min-w-0 flex-1 rounded-xl border border-slate-300 px-3 py-2.5">
        <button class="ops-primary">Search</button><a class="ops-secondary" href="{{ route('pharmacy.suppliers.index') }}">{{ __('operations_ui.clear') }}</a>
    </form>
    <div class="ops-table overflow-hidden ops-panel rounded-2xl border border-slate-200 bg-white">
        <div class="ops-table-title"><h2 class="font-bold">{{ __('operations_ui.suppliers') }}</h2><p>{{ $suppliers->total() }} {{ __('operations_ui.matching') }}</p></div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-4 py-3 text-start">Supplier</th><th class="px-4 py-3 text-start">Contact</th><th class="px-4 py-3 text-start">Orders</th><th class="px-4 py-3 text-start">Invoices</th><th class="px-4 py-3 text-end">Action</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                @forelse ($suppliers as $supplier)
                    <tr>
                        <td class="px-4 py-3"><p class="font-semibold">{{ $supplier->name }}</p><p class="text-xs text-slate-500">{{ $supplier->code }} · <span class="{{ $supplier->is_active ? 'font-semibold text-emerald-700' : 'font-semibold text-red-700' }}">{{ $supplier->is_active ? 'Active' : 'Inactive' }}</span></p></td>
                        <td class="px-4 py-3"><p>{{ $supplier->contact_person ?: '—' }}</p><p class="text-xs text-slate-500">{{ $supplier->phone ?: $supplier->whatsapp ?: '—' }}</p></td>
                        <td class="px-4 py-3">{{ $supplier->purchase_orders_count }}</td>
                        <td class="px-4 py-3">{{ $supplier->invoices_count }}</td>
                        <td class="px-4 py-3 text-end"><div class="ops-actions"><a class="ops-action" href="{{ route('pharmacy.suppliers.edit', $supplier) }}">{{ $scoped ? __('accounts.balance') : 'Edit' }}</a> <a class="ops-action" data-tone="green" href="{{ route('pharmacy.suppliers.statement', $supplier) }}">{{ __('accounts.statement') }}</a> @if(auth()->user()->hasPermission('purchases.pay'))<a class="ops-action" data-tone="green" href="{{ route('pharmacy.suppliers.edit', $supplier) }}#account-payment">{{ __('accounts.make_payment') }}</a>@endif</div></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-4 py-10 text-center text-slate-500">No suppliers found.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if ($suppliers->hasPages())<div class="border-t border-slate-100 px-4 py-3">{{ $suppliers->links() }}</div>@endif
    </div>
</div>
@endsection
