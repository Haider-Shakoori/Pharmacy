@extends('layouts.pharmacy')
@section('title', __('branches.expenses'))
@section('content')
<div class="mx-auto max-w-5xl space-y-5">
    <h1 class="text-3xl font-bold">{{ __('branches.expenses') }}</h1>
    @if($errors->any())<div role="alert" class="rounded-xl bg-red-50 p-3">{{ $errors->first() }}</div>@endif
    @if($locations->isNotEmpty())
    <form method="POST" action="{{ route('pharmacy.accounting.expenses.store') }}" class="grid gap-3 rounded-xl border bg-white p-5 sm:grid-cols-2">
        @csrf
        <input type="hidden" name="currency" value="AFN">
        <input type="hidden" name="business_date" value="{{ $businessDate }}">
        <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', (string) str()->uuid()) }}">
        <label>{{ __('accounts.location') }}<select required name="stock_location_id" class="block w-full rounded border p-2">@foreach($locations as $location)<option value="{{ $location->id }}">{{ $location->name }}</option>@endforeach</select></label>
        <label>{{ __('accounts.amount') }} (AFN)<input required name="amount" type="number" min="0.0001" step="0.0001" class="block w-full rounded border p-2"></label>
        <label>{{ __('branches.expenses') }}<select required name="expense_account_id" class="block w-full rounded border p-2">@foreach($expenseAccounts as $account)<option value="{{ $account->id }}">{{ $account->name }}</option>@endforeach</select></label>
        <label>{{ __('accounts.method') }}<select required name="payment_account_id" class="block w-full rounded border p-2">@foreach($paymentAccounts as $account)<option value="{{ $account->id }}">{{ $account->name }}</option>@endforeach</select></label>
        <label>{{ __('accounts.reference') }}<input name="reference" maxlength="160" class="block w-full rounded border p-2"></label>
        <label>{{ __('accounts.notes') }}<input name="notes" maxlength="2000" class="block w-full rounded border p-2"></label>
        <button class="rounded bg-blue-700 p-2 font-bold text-white">{{ __('branches.post_expense') }}</button>
    </form>
    @endif
    <div class="overflow-x-auto rounded-xl border bg-white p-4">
        @foreach($expenses as $expense)
            <div class="flex flex-wrap items-center gap-3 border-b py-3">
                <span>{{ $expense->expense_number }} · {{ $expense->location?->name }} · {{ $expense->amount }} {{ $expense->currency }} · {{ $expense->status }}</span>
                @if($expense->status === 'posted')
                <form method="POST" action="{{ route('pharmacy.accounting.expenses.reverse', $expense) }}" class="flex gap-2">@csrf<input name="reason" required maxlength="500" placeholder="{{ __('accounts.reverse_reason') }}" class="rounded border p-2"><button class="rounded border p-2 text-red-700">{{ __('accounts.reverse') }}</button></form>
                @endif
            </div>
        @endforeach
        {{ $expenses->links() }}
    </div>
</div>
@endsection
