@extends('layouts.pharmacy')
@section('title', __('branches.financial_reports'))
@section('content')
<div class="space-y-5">
    <div><h1 class="text-3xl font-bold">{{ __('branches.financial_reports') }}</h1><p class="mt-1 text-sm text-slate-500">{{ __('branches.financial_help') }}</p></div>
    <form method="GET" class="flex flex-wrap items-end gap-3 rounded-xl border bg-white p-4">
        <label>{{ __('branches.select') }}<select name="branch_id" class="block rounded-lg border p-2"><option value="">{{ $consolidated ? __('branches.all') : __('branches.authorized_branches') }}</option>@foreach($choices as $choice)<option value="{{ $choice->id }}" @selected($branch_id === $choice->id)>{{ $choice->name }}</option>@endforeach</select></label>
        <label>{{ __('branches.period_from') }}<input type="date" name="from" value="{{ $from }}" class="block rounded-lg border p-2"></label>
        <label>{{ __('branches.period_to') }}<input type="date" name="to" value="{{ $to }}" class="block rounded-lg border p-2"></label>
        <button class="rounded-xl bg-blue-700 px-4 py-2 text-white">{{ __('branches.apply') }}</button>
        <a href="{{ route('pharmacy.branches.reports.export', ['from'=>$from,'to'=>$to,'branch_id'=>$branch_id]) }}" class="rounded-xl border px-4 py-2">{{ __('branches.export_csv') }}</a>
    </form>
    @if($total['unposted_sales'] || $total['non_afn_lines'] || $total['unvalued_transfer_lines'])
        <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">{{ __('branches.report_warning') }}<p>{{ __('branches.unposted_sales') }}: {{ $total['unposted_sales'] }} · {{ __('branches.non_afn_lines') }}: {{ $total['non_afn_lines'] }} · {{ __('branches.unvalued_transfer_lines') }}: {{ $total['unvalued_transfer_lines'] }}</p></div>
    @endif
    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
    @foreach(['revenue','gross_profit','expenses','net_income','cash_balance','total_stock_value','in_transit_value','sale_receivables'] as $metric)
        <div class="rounded-xl border bg-white p-4"><p class="text-sm text-slate-500">{{ __('branches.'.$metric) }}</p><p class="mt-2 text-xl font-bold tabular-nums">{{ $total[$metric] }} AFN</p></div>
    @endforeach
    </div>
    @if($payables !== null)<p class="rounded-xl border bg-white p-4">{{ __('branches.global_payables') }}: <strong>{{ $payables }} AFN</strong></p>@endif
    <div class="overflow-x-auto rounded-xl border bg-white">
    <table class="w-full whitespace-nowrap text-sm"><thead class="bg-slate-50"><tr><th class="p-3 text-start">{{ __('branches.select') }}</th>@foreach(\App\Services\Branches\BranchFinancialReport::METRICS as $metric)<th class="p-3 text-end">{{ __('branches.'.$metric) }}</th>@endforeach</tr></thead>
    <tbody>@foreach($rows as $row)<tr class="border-t"><td class="p-3 font-semibold">{{ $row['kind']==='unallocated'?__('branches.unallocated'):$row['branch_name'] }}</td>@foreach(\App\Services\Branches\BranchFinancialReport::METRICS as $metric)<td class="p-3 text-end tabular-nums">{{ $row[$metric] }}</td>@endforeach</tr>@endforeach</tbody>
    <tfoot class="border-t bg-slate-50 font-bold"><tr><td class="p-3">{{ __('branches.report_total') }}</td>@foreach(\App\Services\Branches\BranchFinancialReport::METRICS as $metric)<td class="p-3 text-end">{{ $total[$metric] }}</td>@endforeach</tr></tfoot></table>
    </div>
    <p class="text-sm text-slate-500">{{ __('branches.financial_basis') }}</p>
</div>
@endsection
