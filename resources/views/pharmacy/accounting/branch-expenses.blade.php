@extends('layouts.pharmacy')
@section('title', __('branches.expenses'))
@section('operations_ui', '1')
@section('content')
<div class="dt-ops space-y-5">
    <header class="ops-heading">
        <div><h1 class="text-3xl font-bold">{{ __('branches.expenses') }}</h1><p class="mt-1 text-sm text-slate-500">{{ __('operations_ui.business_date') }} · {{ $businessDate }}</p></div>
    </header>
    <section class="ops-kpis">
        <article class="ops-kpi"><p>{{ __('branches.expenses') }}</p><p>{{ $expenses->total() }}</p><small>{{ __('operations_ui.matching') }}</small></article>
        <article class="ops-kpi" data-tone="green"><p>{{ __('operations_ui.posted') }}</p><p>{{ $expenses->getCollection()->where('status', 'posted')->count() }}</p><small>{{ __('operations_ui.on_page') }}</small></article>
        <article class="ops-kpi" data-tone="amber"><p>{{ __('accounts.reversed') }}</p><p>{{ $expenses->getCollection()->where('status', 'reversed')->count() }}</p><small>{{ __('operations_ui.on_page') }}</small></article>
    </section>
    @if($errors->any())<div role="alert" class="rounded-xl bg-red-50 p-3 text-red-800">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    @if($locations->isNotEmpty())
    <section class="ops-panel bg-white">
        <div class="ops-table-title"><h2 class="font-bold">{{ __('branches.post_expense') }}</h2></div>
        <form method="POST" action="{{ route('pharmacy.accounting.expenses.store') }}" class="grid gap-4 p-5 sm:grid-cols-2">
            @csrf
            <input type="hidden" name="currency" value="AFN">
            <input type="hidden" name="business_date" value="{{ $businessDate }}">
            <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', (string) str()->uuid()) }}">
            <label class="text-sm font-semibold">{{ __('accounts.location') }}<select required name="stock_location_id" class="mt-1 block w-full rounded border p-2">@foreach($locations as $location)<option value="{{ $location->id }}" @selected(old('stock_location_id') === $location->id)>{{ $location->name }}</option>@endforeach</select></label>
            <label class="text-sm font-semibold">{{ __('accounts.amount') }} (AFN)<input required name="amount" value="{{ old('amount') }}" type="number" min="0.0001" step="0.0001" class="mt-1 block w-full rounded border p-2"></label>
            <label class="text-sm font-semibold">{{ __('branches.expenses') }}<select required name="expense_account_id" class="mt-1 block w-full rounded border p-2">@foreach($expenseAccounts as $account)<option value="{{ $account->id }}" @selected(old('expense_account_id') === $account->id)>{{ $account->name }}</option>@endforeach</select></label>
            <label class="text-sm font-semibold">{{ __('accounts.method') }}<select required name="payment_account_id" class="mt-1 block w-full rounded border p-2">@foreach($paymentAccounts as $account)<option value="{{ $account->id }}" @selected(old('payment_account_id') === $account->id)>{{ $account->name }}</option>@endforeach</select></label>
            <label class="text-sm font-semibold">{{ __('accounts.reference') }}<input name="reference" maxlength="160" value="{{ old('reference') }}" class="mt-1 block w-full rounded border p-2"></label>
            <label class="text-sm font-semibold">{{ __('accounts.notes') }}<input name="notes" maxlength="2000" value="{{ old('notes') }}" class="mt-1 block w-full rounded border p-2"></label>
            <div class="flex justify-end border-t pt-4 sm:col-span-2"><button class="ops-primary">{{ __('branches.post_expense') }}</button></div>
        </form>
    </section>
    @endif
    <section class="ops-panel ops-table bg-white">
        <div class="ops-table-title"><h2 class="font-bold">{{ __('operations_ui.expense_history') }}</h2><p>{{ $expenses->total() }} {{ __('operations_ui.matching') }}</p></div>
        <div class="overflow-x-auto">
            <table class="min-w-[860px] text-sm">
                <thead><tr><th class="p-3 text-start">{{ __('accounts.reference') }}</th><th class="p-3 text-start">{{ __('accounts.location') }}</th><th class="p-3 text-end">{{ __('accounts.amount') }}</th><th class="p-3 text-start">{{ __('inventory_ui.status') }}</th><th class="p-3 text-end">{{ __('inventory_ui.actions') }}</th></tr></thead>
                <tbody>
                    @forelse($expenses as $expense)
                    <tr>
                        <td class="p-3 font-semibold">{{ $expense->expense_number }}</td>
                        <td class="p-3">{{ $expense->location?->name ?? '—' }}</td>
                        <td class="p-3 text-end font-semibold">{{ $expense->amount }} {{ $expense->currency }}</td>
                        <td class="p-3"><span class="ops-badge" data-tone="{{ $expense->status === 'posted' ? 'green' : 'amber' }}">{{ $expense->status === 'posted' ? __('operations_ui.posted') : ($expense->status === 'reversed' ? __('accounts.reversed') : $expense->status) }}</span></td>
                        <td class="p-3">
                            @if($expense->status === 'posted')
                            <form method="POST" action="{{ route('pharmacy.accounting.expenses.reverse', $expense) }}" class="ops-actions">@csrf<input name="reason" required maxlength="500" aria-label="{{ __('accounts.reverse_reason') }}" placeholder="{{ __('accounts.reverse_reason') }}" class="min-w-0 rounded border p-2"><button class="ops-action" data-tone="red">{{ __('accounts.reverse') }}</button></form>
                            @endif
                        </td>
                    </tr>
                    @empty<tr><td colspan="5" class="p-8 text-center text-slate-500">{{ __('operations_ui.no_expenses') }}</td></tr>@endforelse
                </tbody>
            </table>
        </div>
        @if($expenses->hasPages())<div class="p-4">{{ $expenses->links() }}</div>@endif
    </section>
</div>
@endsection
