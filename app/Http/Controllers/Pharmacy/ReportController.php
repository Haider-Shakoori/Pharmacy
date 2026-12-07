<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\ProductBatch;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\StockMovement;
use App\Services\Access\BranchAccess;
use App\Services\Reports\PharmacyReportService;
use App\Support\Exports\SpreadsheetSafeCsv;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function index(Request $request, PharmacyReportService $reports)
    {
        [$from, $to] = $reports->range($request->query('from'), $request->query('to'));

        if (BranchAccess::restricted($request->user())) {
            $user = $request->user();
            $sales = BranchAccess::scope(Sale::query(), $user)->where('status', 'completed')->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to);
            $returns = BranchAccess::scope(SaleReturn::query(), $user)->where('status', 'completed')->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to);
            $movements = BranchAccess::scope(StockMovement::query(), $user)->whereDate('occurred_at', '>=', $from)->whereDate('occurred_at', '<=', $to);
            $batches = BranchAccess::scope(ProductBatch::query(), $user)->where('available_quantity', '>', 0);

            return view('pharmacy.reports.branch', [
                'from' => $from, 'to' => $to,
                'salesTotal' => $sales->clone()->sum('grand_total'),
                'returnsTotal' => $returns->clone()->sum('refund_total'),
                'stockCount' => $batches->count(),
                'sales' => $sales->with('location')->latest('completed_at')->paginate(25, ['*'], 'sales_page')->withQueryString(),
                'returns' => $returns->with('sale')->latest('completed_at')->paginate(25, ['*'], 'returns_page')->withQueryString(),
                'movements' => $movements->with(['medicine', 'location'])->latest('occurred_at')->paginate(25, ['*'], 'movements_page')->withQueryString(),
            ]);
        }

        return view('pharmacy.reports.index', [
            'from' => $from,
            'to' => $to,
            'summary' => $reports->summary($from, $to),
            'sales' => $reports->sales($from, $to),
            'returns' => $reports->returns($from, $to),
            'purchases' => $reports->purchases($from, $to),
            'movements' => $reports->movements($from, $to),
            'nearExpiry' => $reports->nearExpiry(),
            'lowStock' => $reports->lowStock(),
        ]);
    }

    public function export(Request $request, PharmacyReportService $reports): StreamedResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'in:sales,returns,purchases,movements'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        [$from, $to] = $reports->range($validated['from'] ?? null, $validated['to'] ?? null);
        $headers = $reports->exportHeaders($validated['type']);
        $user = $request->user();
        if (BranchAccess::restricted($user)) {
            abort_if($validated['type'] === 'purchases', 403, __('branch_access.central_only'));
            $rows = match ($validated['type']) {
                'sales' => BranchAccess::scope(Sale::query(), $user)->where('status', 'completed')->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)
                    ->orderBy('business_date')->get()->map(fn (Sale $sale) => [$sale->sale_number, $sale->business_date->toDateString(), $sale->grand_total, $sale->discount_total, $sale->paid_total, $sale->due_total, $sale->payment_status]),
                'returns' => BranchAccess::scope(SaleReturn::query(), $user)->where('status', 'completed')->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)
                    ->orderBy('business_date')->get()->map(fn (SaleReturn $return) => [$return->return_number, $return->business_date->toDateString(), $return->refund_total, $return->reason]),
                'movements' => BranchAccess::scope(StockMovement::query(), $user)->with(['medicine', 'batch'])->whereDate('occurred_at', '>=', $from)->whereDate('occurred_at', '<=', $to)
                    ->orderBy('occurred_at')->get()->map(fn (StockMovement $movement) => [$movement->occurred_at->toDateTimeString(), $movement->medicine?->brand_name, $movement->batch?->batch_number, $movement->movement_type, $movement->quantity_delta, $movement->balance_after, $movement->source_type, $movement->source_id]),
            };

            return response()->streamDownload(function () use ($rows, $headers): void {
                $out = fopen('php://output', 'w');
                fputcsv($out, $headers);
                foreach ($rows as $row) {
                    fputcsv($out, SpreadsheetSafeCsv::row($row));
                }
                fclose($out);
            }, "branch-{$validated['type']}-{$from}-to-{$to}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return response()->streamDownload(function () use ($reports, $validated, $from, $to, $headers): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headers);
            foreach ($reports->exportRows($validated['type'], $from, $to) as $row) {
                fputcsv($out, SpreadsheetSafeCsv::row($row));
            }
            fclose($out);
        }, "{$validated['type']}-{$from}-to-{$to}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
