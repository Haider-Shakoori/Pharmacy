<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Services\Branches\BranchFinancialReport;
use App\Services\Reports\PharmacyReportService;
use App\Support\Exports\SpreadsheetSafeCsv;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

final class BranchReportController extends Controller
{
    public function index(Request $request, BranchFinancialReport $reports, PharmacyReportService $dates): View
    {
        return view('pharmacy.branches.reports', $this->data($request, $reports, $dates));
    }

    public function export(Request $request, BranchFinancialReport $reports, PharmacyReportService $dates): Response
    {
        // Materialize before the tenant middleware and authorization transaction
        // end; no deferred callback may query a different tenant.
        $report = $this->data($request, $reports, $dates);
        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['Branch', 'Period from', 'Period to', 'Currency', ...BranchFinancialReport::METRICS, 'unposted_sales', 'non_afn_lines', 'unvalued_transfer_lines'], escape: '');
        foreach ($report['rows'] as $row) {
            fputcsv($out, SpreadsheetSafeCsv::row([
                $row['kind'] === 'unallocated' ? __('branches.unallocated') : $row['branch_name'], $report['from'], $report['to'], 'AFN',
                ...array_map(fn ($key) => $row[$key], BranchFinancialReport::METRICS),
                $row['unposted_sales'], $row['non_afn_lines'], $row['unvalued_transfer_lines'],
            ]), escape: '');
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="branch-financial-report.csv"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function data(Request $request, BranchFinancialReport $reports, PharmacyReportService $dates): array
    {
        $validated = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'branch_id' => ['nullable', 'string', 'max:26']]);
        [$from,$to] = $dates->range($validated['from'] ?? null, $validated['to'] ?? null);

        return $reports->report((int) $request->user()->id, $from, $to, $validated['branch_id'] ?? null);
    }
}
