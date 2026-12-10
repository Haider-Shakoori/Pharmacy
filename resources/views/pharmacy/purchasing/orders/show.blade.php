@extends('layouts.pharmacy')
@section('title', $order->number.' — '.__('pharmacy.product'))
@section('content')
<div role="note" class="mx-auto mb-4 max-w-7xl rounded-xl border border-blue-200 bg-blue-50 p-3 text-sm text-blue-900">
    Purchase order actions may affect inventory and supplier balances. Verify quantities, pricing and supplier details before submitting or receiving.
</div>
<div class="mx-auto max-w-7xl space-y-5">
    <div class="flex flex-col justify-between gap-3 lg:flex-row lg:items-end">
        <div><p class="text-sm font-semibold text-teal-700">Purchase order</p><h1 class="text-3xl font-bold">{{ $order->number }}</h1><p class="mt-1 text-sm text-slate-500">{{ $order->supplier->name }} · {{ str($order->status)->headline() }}</p></div>
        <div class="flex flex-wrap gap-2">
            @if ($order->status === 'cancelled' && $order->receipts->contains(fn ($receipt) => $receipt->inventory_posted_at !== null) && $order->invoices->contains('status', 'cancelled') && auth()->user()->hasPermission('purchases.manage'))
                <a href="{{ route('pharmacy.purchase-orders.create', ['corrected_from' => $order->id]) }}" class="rounded-xl bg-teal-700 px-4 py-2.5 text-sm font-bold text-white">Create corrected purchase</a>
            @endif
            @if (in_array($order->status, ['draft','approved'], true) && $order->receipts->isEmpty() && $order->invoices->isEmpty() && auth()->user()->hasPermission('purchases.manage'))
                <a href="{{ route('pharmacy.purchase-orders.edit', $order) }}" class="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-bold">{{ $order->status === 'approved' ? 'Edit and reapprove' : 'Edit purchase' }}</a>
            @endif
            @if ($order->status === 'draft')<form method="POST" action="{{ route('pharmacy.purchase-orders.submit', $order) }}">@csrf<button class="rounded-xl bg-teal-700 px-4 py-2.5 text-sm font-bold text-white">Submit</button></form>@endif
            @if ($order->status === 'submitted' && auth()->user()->hasPermission('purchases.approve'))<form method="POST" action="{{ route('pharmacy.purchase-orders.approve', $order) }}">@csrf<button class="rounded-xl bg-emerald-700 px-4 py-2.5 text-sm font-bold text-white">Approve</button></form>@endif
            @if (in_array($order->status, ['approved','partially_received'], true) && auth()->user()->hasPermission('purchases.manage'))<a href="{{ route('pharmacy.purchase-receipts.create', $order) }}" class="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-bold text-white">Capture goods receipt</a>@endif
            @if (in_array($order->status, ['draft','submitted','approved'], true) && $order->receipts->isEmpty())<form method="POST" action="{{ route('pharmacy.purchase-orders.cancel', $order) }}">@csrf<button class="rounded-xl border border-red-200 bg-white px-4 py-2.5 text-sm font-bold text-red-700">Cancel</button></form>@endif
        </div>
    </div>

    @if ($order->status === 'received' && $order->invoices->count() === 1 && $order->invoices->first()->status === 'open' && (float) $order->invoices->first()->paid_total === 0.0 && auth()->user()->hasPermission('purchases.manage') && auth()->user()->hasPermission('inventory.adjust') && auth()->user()->hasPermission('accounting.manage'))
        <details class="rounded-2xl border border-amber-200 bg-white p-4">
            <summary class="cursor-pointer font-bold text-amber-900">{{ __('purchase_returns.return_entire') }}</summary>
            <p class="mt-2 text-sm text-slate-600">{{ __('purchase_returns.reverse_help') }}</p>
            <form method="POST" action="{{ route('pharmacy.purchase-orders.reverse-unpaid', $order) }}" class="mt-3 space-y-3" onsubmit="return confirm(this.dataset.confirm)" data-confirm="{{ __('purchase_returns.confirm_reverse') }}">
                @csrf
                <label class="block text-sm font-semibold">{{ __('purchase_returns.reason') }} <textarea name="reason" required maxlength="1000" class="mt-1 w-full rounded-xl border border-slate-300 p-3">{{ old('reason') }}</textarea></label>
                <button class="rounded-xl bg-red-700 px-4 py-2.5 text-sm font-bold text-white">{{ __('purchase_returns.full_reversal') }}</button>
            </form>
        </details>
    @endif
    @error('purchase_return')<div role="alert" class="rounded-xl bg-red-50 p-3 text-sm text-red-700">{{ $message }}</div>@enderror

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        @foreach ([['Subtotal',$order->subtotal],['Discount',$order->discount_total],['Landed cost',$order->landed_cost_total],['Grand total',$order->grand_total]] as [$label,$value])
            <div class="rounded-2xl border border-slate-200 bg-white p-4"><p class="text-xs font-semibold uppercase text-slate-500">{{ $label }}</p><p class="mt-2 text-xl font-bold">{{ number_format((float) $value, 2) }} {{ $order->currency }}</p></div>
        @endforeach
    </div>

    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white">
        <div class="border-b border-slate-100 p-4"><h2 class="font-bold">Order lines</h2></div>
        <div class="overflow-x-auto"><table class="min-w-full text-sm">
            <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-4 py-3 text-start">{{ __('purchase_returns.medicine') }}</th><th class="px-4 py-3 text-end">Qty</th><th class="px-4 py-3 text-end">Unit cost</th><th class="px-4 py-3 text-end">Discount</th><th class="px-4 py-3 text-end">Landed</th><th class="px-4 py-3 text-end">Total</th></tr></thead>
            <tbody class="divide-y divide-slate-100">@foreach ($order->lines as $line)<tr><td class="px-4 py-3"><p class="font-semibold">{{ $line->description }}</p><p class="text-xs text-slate-500">{{ $line->medicine->generic_name }}</p></td><td class="px-4 py-3 text-end">{{ $line->ordered_quantity }}</td><td class="px-4 py-3 text-end">{{ $line->unit_cost }}</td><td class="px-4 py-3 text-end">{{ $line->discount_amount }}</td><td class="px-4 py-3 text-end">{{ $line->landed_cost_allocated }}</td><td class="px-4 py-3 text-end font-semibold">{{ $line->line_total }}</td></tr>@endforeach</tbody>
        </table></div>
    </section>

    @if (in_array($order->status, ['approved','partially_received','received'], true) && $order->invoices->isEmpty() && auth()->user()->hasPermission('purchases.manage'))
    <section class="rounded-2xl border border-slate-200 bg-white p-5">
        <h2 class="font-bold">Record supplier invoice</h2>
        <form method="POST" action="{{ route('pharmacy.purchase-invoices.store', $order) }}" class="mt-4 grid gap-3 md:grid-cols-4">
            @csrf
            <input name="supplier_invoice_number" placeholder="Supplier invoice #" class="rounded-xl border border-slate-300 px-3 py-2.5">
            <input type="date" name="invoice_date" value="{{ now()->toDateString() }}" required class="rounded-xl border border-slate-300 px-3 py-2.5">
            <input type="date" name="due_date" class="rounded-xl border border-slate-300 px-3 py-2.5">
            <select name="goods_receipt_id" @required($scoped) class="rounded-xl border border-slate-300 px-3 py-2.5">
                @if (! $scoped)
                    <option value="">No linked GRN</option>
                @endif
                @foreach ($order->receipts as $receipt)
                    <option value="{{ $receipt->id }}">{{ $receipt->receipt_number }}</option>
                @endforeach
            </select>
            <input name="notes" placeholder="Notes" class="rounded-xl border border-slate-300 px-3 py-2.5 md:col-span-3">
            <button class="rounded-xl bg-teal-700 px-4 py-2.5 text-sm font-bold text-white">Record invoice</button>
        </form>
    </section>
    @endif

    @foreach ($order->invoices as $invoice)
    <section class="rounded-2xl border border-slate-200 bg-white p-5">
        <div class="flex flex-col justify-between gap-2 sm:flex-row"><div><h2 class="font-bold">{{ $invoice->invoice_number }}</h2><p class="text-sm text-slate-500">Supplier ref: {{ $invoice->supplier_invoice_number ?: '—' }} · {{ str($invoice->status)->headline() }}</p></div><div class="text-end"><p class="text-sm text-slate-500">Balance</p><p class="text-xl font-bold">{{ $invoice->balance_due }} {{ $invoice->currency }}</p></div></div>
        @if (auth()->user()->hasPermission('purchases.pay') && ! in_array($invoice->status, ['paid', 'cancelled'], true))
        <form method="POST" action="{{ route('pharmacy.supplier-payments.store', $invoice) }}" class="mt-4 grid gap-3 md:grid-cols-6">
            @if($scoped)<input type="hidden" name="stock_location_id" value="{{ $order->stock_location_id }}">@endif
            @csrf
            <input type="number" step="0.0001" min="0.0001" max="{{ $invoice->balance_due }}" name="amount" placeholder="Amount" required class="rounded-xl border border-slate-300 px-3 py-2.5">
            <input name="currency" value="{{ $invoice->currency }}" readonly class="rounded-xl border border-slate-300 bg-slate-50 px-3 py-2.5">
            <select name="method" required class="rounded-xl border border-slate-300 px-3 py-2.5"><option value="cash">Cash</option><option value="bank">Bank</option><option value="hawala">Hawala</option><option value="other">Other</option></select>
            <input name="reference" placeholder="Reference" class="rounded-xl border border-slate-300 px-3 py-2.5">
            <input type="datetime-local" name="paid_at" value="{{ now()->format('Y-m-d\TH:i') }}" required class="rounded-xl border border-slate-300 px-3 py-2.5">
            <button class="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-bold text-white">Record payment</button>
            <input type="hidden" name="idempotency_key" value="{{ (string) str()->ulid() }}">
        </form>
        @endif
        @if ($invoice->payments->isNotEmpty())<div class="mt-4 border-t border-slate-100 pt-3 text-sm">@foreach ($invoice->payments as $payment)<div class="flex justify-between py-1"><span>{{ $payment->payment_number }} · {{ ucfirst($payment->method) }}</span><span>{{ $payment->amount }} {{ $payment->currency }}</span></div>@endforeach</div>@endif
    </section>
    @endforeach

    @if ($order->receipts->isNotEmpty())
    <section class="rounded-2xl border border-slate-200 bg-white p-5">
        <h2 class="font-bold">Goods receipts & inventory posting</h2>
        <p class="mt-1 text-sm text-slate-500">Posting creates product batches and immutable stock movements exactly once.</p>
        <div class="mt-3 space-y-3">
            @foreach ($order->receipts as $receipt)
                <div class="rounded-xl border border-slate-200 p-3 text-sm">
                    <div class="flex flex-col justify-between gap-2 sm:flex-row sm:items-center">
                        <div>
                            <p class="font-semibold">{{ $receipt->receipt_number }}</p>
                            <p class="text-xs text-slate-500">{{ $receipt->lines->count() }} lines · {{ $receipt->received_at->format('Y-m-d H:i') }} · {{ str($receipt->status)->headline() }}</p>
                        </div>
                        @if ($receipt->inventory_posted_at)
                            <span class="rounded-lg bg-emerald-50 px-3 py-2 text-xs font-bold text-emerald-800">Posted {{ $receipt->inventory_posted_at->format('Y-m-d H:i') }}</span>
                            @if ($order->status === 'received' && $order->invoices->count() === 1 && in_array($order->invoices->first()->status, ['open','partially_paid','paid'], true) && auth()->user()->hasPermission('purchases.manage') && auth()->user()->hasPermission('inventory.adjust') && auth()->user()->hasPermission('accounting.manage') && auth()->user()->hasPermission('purchases.pay'))
                                <details class="w-full rounded-xl border border-slate-200 p-3">
                                    <summary class="cursor-pointer font-bold">{{ __('purchase_returns.return_selected') }}</summary>
                                    <p class="my-2 text-xs text-slate-600">{{ __('purchase_returns.return_help') }}</p>
                                    <form method="POST" action="{{ route('pharmacy.purchase-orders.return-line', $order) }}" class="grid gap-2 sm:grid-cols-2" onsubmit="return confirm(this.dataset.confirm)" data-confirm="{{ __('purchase_returns.confirm_return') }}">
                                        @csrf
                                        <input type="hidden" name="idempotency_key" value="{{ (string) str()->uuid() }}">
                                        <label>{{ __('purchase_returns.medicine') }}<select name="receipt_line_id" required class="block w-full rounded-lg border border-slate-300 p-2">@foreach($receipt->lines as $line)<option value="{{ $line->id }}">{{ $line->medicine->brand_name }} · {{ $line->batch_number ?: '—' }} · {{ __('purchase_returns.received') }} {{ $line->received_quantity }}</option>@endforeach</select></label>
                                        <label>{{ __('purchase_returns.quantity') }}<input type="number" name="quantity" min="0.0001" step="0.0001" required class="block w-full rounded-lg border border-slate-300 p-2"></label>
                                        <label>{{ __('purchase_returns.reason') }}<input name="reason" required maxlength="160" class="block w-full rounded-lg border border-slate-300 p-2"></label>
                                        @if((float) $order->landed_cost_total > 0)
                                            <label>{{ __('purchase_returns.landed_treatment') }}<select name="landed_cost_treatment" required class="block w-full rounded-lg border border-slate-300 p-2"><option value="">{{ __('purchase_returns.choose') }}</option><option value="refundable">{{ __('purchase_returns.refundable') }}</option><option value="non_refundable">{{ __('purchase_returns.non_refundable') }}</option></select><small class="text-slate-500">{{ __('purchase_returns.landed_help') }}</small></label>
                                        @endif
                                        <label>{{ __('purchase_returns.settlement') }}<select name="settlement_method" required class="block w-full rounded-lg border border-slate-300 p-2"><option value="bank">{{ __('purchase_returns.bank_refund') }}</option><option value="cash">{{ __('purchase_returns.cash_refund') }}</option><option value="credit">{{ __('purchase_returns.supplier_credit') }}</option></select></label>
                                        <label>{{ __('purchase_returns.refund_reference') }}<input name="refund_reference" maxlength="120" class="block w-full rounded-lg border border-slate-300 p-2"></label>
                                        <button class="rounded-lg bg-red-700 px-3 py-2 font-bold text-white">{{ __('purchase_returns.record_return') }}</button>
                                    </form>
                                </details>
                            @endif
                        @elseif (auth()->user()->hasPermission('inventory.manage'))
                            <form method="POST" action="{{ route('pharmacy.inventory.receipts.post', $receipt) }}" class="flex gap-2">
                                @csrf
                                <select name="stock_location_id" required class="rounded-lg border border-slate-300 px-2 py-2 text-xs">
                                    @foreach ($stockLocations as $location)
                                        <option value="{{ $location->id }}">{{ $location->branch->name }} · {{ $location->name }}</option>
                                    @endforeach
                                </select>
                                <button class="rounded-lg bg-teal-700 px-3 py-2 text-xs font-bold text-white">Post to inventory</button>
                            </form>
                        @else
                            <span class="text-xs font-semibold text-amber-700">Awaiting inventory authorization</span>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    </section>
    @endif
    @error('supplier_credit')<div role="alert" class="rounded-xl bg-red-50 p-3 text-sm text-red-700">{{ $message }}</div>@enderror
    @if ($availableCredits->isNotEmpty() && auth()->user()->hasPermission('purchases.pay') && auth()->user()->hasPermission('accounting.manage'))
        <section class="rounded-2xl border border-slate-200 bg-white p-5">
            <h2 class="font-bold">Available supplier credits</h2>
            <p class="mt-1 text-sm text-slate-500">Apply a recorded credit to an outstanding invoice from the same supplier. No new cash payment is recorded.</p>
            @foreach ($availableCredits as $credit)
                <div class="mt-3 rounded-xl border border-slate-200 p-3">
                    <p class="text-sm font-semibold">{{ $credit['movement']->medicine?->brand_name }} · {{ $credit['remaining'] }} AFN · {{ $credit['movement']->metadata['refund_reference'] ?? '' }}</p>
                    @if ($creditTargets->isNotEmpty())
                        <form method="POST" action="{{ route('pharmacy.purchase-orders.apply-supplier-credit', $order) }}" class="mt-3 grid gap-3 sm:grid-cols-3">
                            @csrf
                            <input type="hidden" name="credit_id" value="{{ $credit['movement']->id }}">
                            <input type="hidden" name="idempotency_key" value="{{ (string) str()->uuid() }}">
                            <select name="invoice_id" required class="rounded-lg border border-slate-300 p-2">@foreach ($creditTargets as $target)<option value="{{ $target->id }}">{{ $target->invoice_number }} · Due {{ $target->balance_due }}</option>@endforeach</select>
                            <input type="number" name="amount" aria-label="Credit amount" step="0.0001" min="0.0001" max="{{ $credit['remaining'] }}" required class="rounded-lg border border-slate-300 p-2">
                            <button class="rounded-lg bg-teal-700 px-3 py-2 text-sm font-bold text-white">Apply supplier credit</button>
                        </form>
                    @else
                        <p class="mt-2 text-xs text-slate-500">No other outstanding AFN invoice is available.</p>
                    @endif
                </div>
            @endforeach
        </section>
    @endif
    @if ($returnHistory->isNotEmpty())
        <section class="rounded-2xl border border-slate-200 bg-white p-5">
            <h2 class="font-bold">{{ __('purchase_returns.return_history') }}</h2>
            <div class="mt-3 overflow-x-auto">
                <table class="w-full text-sm"><thead><tr class="text-start text-slate-500"><th class="p-2 text-start">{{ __('purchase_returns.medicine') }}</th><th class="p-2 text-start">{{ __('purchase_returns.returned_quantity') }}</th><th class="p-2 text-start">{{ __('purchase_returns.reason') }}</th><th class="p-2 text-start">{{ __('purchase_returns.credit') }}</th><th class="p-2 text-start">{{ __('purchase_returns.settlement_history') }}</th><th class="p-2 text-start">{{ __('purchase_returns.date_user') }}</th></tr></thead>
                    <tbody>@foreach ($returnHistory as $movement)
                        <tr class="border-t border-slate-100"><td class="p-2">{{ $movement->medicine?->brand_name }}</td><td class="p-2">{{ ltrim($movement->quantity_delta, '-') }}</td><td class="p-2">{{ $movement->reason }}</td><td class="p-2">{{ $movement->metadata['credit_amount'] ?? '—' }}</td><td class="p-2">{{ $movement->metadata['settlement_method'] ?? 'bank' }} · {{ match ($movement->metadata['settlement_method'] ?? 'bank') { 'credit' => $movement->metadata['supplier_credit'] ?? '0', 'cash' => $movement->metadata['cash_refund'] ?? '0', default => $movement->metadata['bank_refund'] ?? '—' } }} {{ $movement->metadata['refund_reference'] ?? '' }}</td><td class="p-2">{{ $movement->occurred_at->format('Y-m-d H:i') }} / {{ $movement->actor_id }}</td></tr>
                    @endforeach</tbody>
                </table>
            </div>
        </section>
    @endif
</div>
@endsection
