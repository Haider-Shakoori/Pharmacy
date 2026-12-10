@extends('layouts.pharmacy')

@section('title', 'Return '.$sale->sale_number.' — '.__('pharmacy.product'))

@section('content')
<div class="mx-auto max-w-4xl space-y-5">
    <div><p class="text-sm font-semibold text-blue-700">Sale return</p><h1 class="mt-1 text-3xl font-bold">Return {{ $sale->sale_number }}</h1><p class="mt-1 text-sm text-slate-500">Returns are tied to the original sold batches. Expired, quarantined or recalled stock is not restored to sellable inventory.</p></div>

    @if ($errors->any())
        <div role="alert" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900">
            <p class="font-bold">Return was not posted.</p>
            <ul class="mt-2 list-disc space-y-1 ps-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif
    <form method="POST" action="{{ route('pharmacy.returns.store', $sale) }}" class="space-y-5">
        @csrf
        <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', (string) \Illuminate\Support\Str::uuid()) }}">

        <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white">
            <div class="overflow-x-auto"><table class="min-w-[680px] w-full text-sm">
                <thead class="bg-slate-50"><tr><th class="px-4 py-3 text-start">Item</th><th class="px-4 py-3 text-end">Sold</th><th class="px-4 py-3 text-end">Already returned</th><th class="px-4 py-3 text-end">Return qty</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($sale->lines as $index => $line)
                        <tr>
                            <td class="px-4 py-3"><strong>{{ $line->description }}</strong><div class="text-xs text-slate-500">{{ number_format((float) $line->line_total, 2) }} AFN net line value</div></td>
                            <td class="px-4 py-3 text-end">{{ rtrim(rtrim($line->quantity, '0'), '.') }}</td>
                            <td class="px-4 py-3 text-end">{{ rtrim(rtrim((string) ($line->returned_quantity ?? 0), '0'), '.') }}</td>
                            <td class="px-4 py-3 text-end">
                                <input type="hidden" name="lines[{{ $index }}][sale_line_id]" value="{{ $line->id }}">
                                <input type="number" min="0" max="{{ max(0, (float)$line->quantity-(float)($line->returned_quantity ?? 0)) }}" step="0.0001" name="lines[{{ $index }}][quantity]" value="{{ old('lines.'.$index.'.quantity', 0) }}" aria-label="Return quantity for {{ $line->description }}" class="w-28 rounded-lg border border-slate-300 px-2 py-2 text-end">
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5">
            <label class="block"><span class="text-sm font-semibold">Return reason</span><textarea name="reason" required rows="3" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2.5">{{ old('reason') }}</textarea></label>
            <p class="mt-4 text-sm font-semibold">{{ __('accounts.balance') }}: {{ $sale->due_total }} AFN</p>
            <div class="mt-3 space-y-3" x-data="{ refunds: @js(array_values(old('refunds', [['method' => (float) $sale->due_total > 0 ? 'credit' : 'cash', 'amount' => '', 'reference' => '']])))}">
                <template x-for="(refund, index) in refunds" :key="index">
                    <div class="grid gap-2 sm:grid-cols-[1fr_1fr_1fr_auto]">
                        <select :name="'refunds['+index+'][method]'" x-model="refund.method" aria-label="{{ __('accounts.method') }}" class="rounded-xl border border-slate-300 px-3 py-2">
                            @foreach(['credit','cash','bank','mobile'] as $method)
                                <option value="{{ $method }}">{{ __('accounts.'.$method) }}</option>
                            @endforeach
                        </select>
                        <input type="number" step="0.0001" min="0.0001" :name="'refunds['+index+'][amount]'" x-model="refund.amount" required aria-label="{{ __('accounts.amount') }}" class="rounded-xl border border-slate-300 px-3 py-2">
                        <input :name="'refunds['+index+'][reference]'" x-model="refund.reference" maxlength="160" placeholder="{{ __('accounts.reference') }}" class="rounded-xl border border-slate-300 px-3 py-2">
                        <button type="button" x-show="refunds.length > 1" @click="refunds.splice(index,1)" class="rounded-lg border px-3 py-2" aria-label="{{ __('accounts.remove_refund') }}">×</button>
                    </div>
                </template>
                <button type="button" x-show="refunds.length < 4" @click="refunds.push({method:'cash',amount:'',reference:''})" class="rounded-lg border px-3 py-2">{{ __('accounts.add_refund') }}</button>
            </div>
            <p class="mt-2 text-xs text-slate-500">{{ __('accounts.debt_first_refund') }}</p>
        </section>

        <div class="flex gap-3"><button class="rounded-xl bg-blue-700 px-5 py-3 font-bold text-white">Complete return</button><a href="{{ route('pharmacy.pos.receipt', $sale) }}" class="px-4 py-3 text-sm font-semibold">Cancel</a></div>
    </form>
</div>
@endsection
