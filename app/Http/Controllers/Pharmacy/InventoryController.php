<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\StockLocation;
use App\Services\Branches\WebBranchContext;
use App\Services\Inventory\ImportInventoryStock;
use App\Services\Settings\PharmacySettings;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InventoryController extends Controller
{
    public function index(
        Request $request,
        PharmacySettings $settings,
        TenantContext $tenantContext,
        WebBranchContext $branch,
    ): View {
        $search = trim((string) $request->query('search'));
        $status = (string) $request->query('status');
        $expiry = (string) $request->query('expiry');
        $location = (string) $request->query('location');
        $eligibility = (string) $request->query('eligibility');
        $policy = $settings->inventory($tenantContext->tenant());
        $nearExpiryDate = today()->addDays((int) $policy['near_expiry_days']);
        $perPage = (int) $request->query('per_page', 15);
        if (! in_array($perPage, [15, 25, 50, 100], true)) {
            $perPage = 15;
        }

        // Portfolio totals are deliberately unfiltered: filters only change the table.
        $totals = ProductBatch::query()->when($branch->scoped($request), fn ($query) => $query->whereIn('stock_location_id', $branch->locations($request)->select('id')))->selectRaw(
            'COALESCE(SUM(CASE WHEN available_quantity > 0 THEN available_quantity * purchase_cost ELSE 0 END), 0) AS stock_cost, '
            ."COALESCE(SUM(CASE WHEN status = 'active' AND available_quantity > 0 AND sale_price IS NOT NULL AND (expires_at IS NULL OR expires_at >= ?) THEN available_quantity * purchase_cost ELSE 0 END), 0) AS sellable_cost, "
            ."COALESCE(SUM(CASE WHEN status = 'active' AND available_quantity > 0 AND sale_price IS NOT NULL AND (expires_at IS NULL OR expires_at >= ?) THEN available_quantity * COALESCE(sale_price, 0) ELSE 0 END), 0) AS sellable_value, "
            .'COALESCE(SUM(CASE WHEN available_quantity > 0 THEN available_quantity ELSE 0 END), 0) AS quantity, '
            .'SUM(CASE WHEN available_quantity > 0 THEN 1 ELSE 0 END) AS on_hand_batches, '
            ."SUM(CASE WHEN status = 'active' AND available_quantity > 0 AND sale_price IS NOT NULL AND (expires_at IS NULL OR expires_at >= ?) THEN 1 ELSE 0 END) AS sellable_batches",
            [today()->toDateString(), today()->toDateString(), today()->toDateString()],
        )->first();

        if ($location !== '') {
            $branch->assertLocation($request, $location);
        }
        $batches = ProductBatch::query()->when($branch->scoped($request), fn ($query) => $query->whereIn('stock_location_id', $branch->locations($request)->select('id')))
            ->with(['medicine:id,medicine_code,brand_name,generic_name,strength,dosage_form,reorder_level', 'location.branch'])
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('batch_number', 'like', "%{$search}%")
                ->orWhereHas('medicine', fn ($medicine) => $medicine
                    ->where('brand_name', 'like', "%{$search}%")
                    ->orWhere('generic_name', 'like', "%{$search}%")
                    ->orWhere('medicine_code', 'like', "%{$search}%"))))
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->when($location !== '', fn ($query) => $query->where('stock_location_id', $location))
            ->when($expiry === 'expired', fn ($query) => $query->whereDate('expires_at', '<', today()))
            ->when($expiry === 'near', fn ($query) => $query
                ->whereDate('expires_at', '>=', today())
                ->whereDate('expires_at', '<=', $nearExpiryDate))
            ->when($expiry === 'no_expiry', fn ($query) => $query->whereNull('expires_at'))
            ->when($eligibility === 'sellable', fn ($query) => $query
                ->where('status', 'active')
                ->where('available_quantity', '>', 0)
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhereDate('expires_at', '>=', today())))
            ->when($eligibility === 'blocked', fn ($query) => $query->where(fn ($query) => $query
                ->where('status', '!=', 'active')
                ->orWhere('available_quantity', '<=', 0)
                ->orWhereDate('expires_at', '<', today())))
            ->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expires_at')
            ->paginate($perPage)
            ->withQueryString();

        return view('pharmacy.inventory.index', [
            'batches' => $batches,
            'locations' => ($branch->scoped($request) ? $branch->locations($request) : StockLocation::query())->with('branch')->where('is_active', true)->orderBy('name')->get(),
            'search' => $search,
            'status' => $status,
            'expiry' => $expiry,
            'location' => $location,
            'eligibility' => $eligibility,
            'policy' => $policy,
            'perPage' => $perPage,
            'totals' => $totals,
            'medicines' => Medicine::query()->where('is_active', true)->orderBy('brand_name')->get(['id', 'medicine_code', 'brand_name']),
        ]);
    }

    public function template(Request $request, ImportInventoryStock $importer, WebBranchContext $branch): StreamedResponse
    {
        abort_unless($request->user()->hasPermission('inventory.adjust'), 403);
        $data = $request->validate(['stock_location_id' => ['required', 'ulid']]);
        $branch->assertLocation($request, $data['stock_location_id']);
        $location = StockLocation::query()->where('is_active', true)->findOrFail($data['stock_location_id']);
        $token = $importer->token($location);

        return response()->streamDownload(function () use ($token): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ImportInventoryStock::HEADERS, ',', '"', '');
            $safe = static function (?string $value): string {
                $value = $value ?? '';

                return preg_match('/^[=+@\-\t\r\n]/u', $value) ? "'".$value : $value;
            };
            foreach (Medicine::query()->where('is_active', true)->select(['id', 'medicine_code', 'brand_name', 'strength'])->lazyById(500) as $medicine) {
                fputcsv($output, [$medicine->id, $safe($medicine->medicine_code), $safe($medicine->brand_name), $safe($medicine->strength), '', '', '', '', '', $token], ',', '"', '');
            }
            fclose($output);
        }, 'inventory-stock-template.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function import(Request $request, ImportInventoryStock $importer, WebBranchContext $branch): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('inventory.adjust') && $request->user()->hasPermission('accounting.manage'), 403);
        $data = $request->validate([
            'stock_location_id' => ['required', 'ulid'],
            'csv' => ['required', 'file', 'extensions:csv', 'max:20480'],
            'confirm_add_stock' => ['accepted'],
        ]);
        $branch->assertLocation($request, $data['stock_location_id']);
        $location = StockLocation::query()->where('is_active', true)->findOrFail($data['stock_location_id']);
        $result = $importer->import($request->file('csv')->getRealPath(), $location, $request->user()->id);

        return back()->with('success', __('inventory_import.success', $result));
    }

    public function show(ProductBatch $productBatch, Request $request, WebBranchContext $branch): View
    {
        $branch->assertLocation($request, (string) $productBatch->stock_location_id);

        return view('pharmacy.inventory.show', [
            'batch' => $productBatch->load([
                'medicine',
                'supplier',
                'location.branch',
                'movements' => fn ($query) => $query->latest('occurred_at')->limit(100),
                'statusEvents' => fn ($query) => $query->latest('changed_at')->limit(50),
            ]),
        ]);
    }

    public function export(Request $request, WebBranchContext $branch): StreamedResponse
    {
        $data = $request->validate([
            'type' => ['nullable', 'in:filtered,expired,low_stock'],
            'location' => ['nullable', 'ulid'],
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', 'max:32'],
            'expiry' => ['nullable', 'string', 'max:32'],
        ]);
        $type = $data['type'] ?? 'filtered';
        $query = ProductBatch::query()
            ->when($branch->scoped($request), fn ($q) => $q->whereIn('stock_location_id', $branch->locations($request)->select('id')))
            ->with(['medicine', 'location.branch']);
        if (isset($data['location'])) {
            $branch->assertLocation($request, $data['location']);
            $query->where('stock_location_id', $data['location']);
        }
        if ($type === 'expired') {
            $query->whereDate('expires_at', '<', today())->where('available_quantity', '>', 0);
        }
        if (filled($data['search'] ?? null)) {
            $pattern = '%'.$data['search'].'%';
            $query->where(fn ($q) => $q->where('batch_number', 'like', $pattern)
                ->orWhereHas('medicine', fn ($m) => $m->where('brand_name', 'like', $pattern)->orWhere('medicine_code', 'like', $pattern)));
        }
        if (filled($data['status'] ?? null)) {
            $query->where('status', $data['status']);
        }
        if (($data['expiry'] ?? null) === 'expired') {
            $query->whereDate('expires_at', '<', today());
        }
        $rows = $query->orderBy('expires_at')->get();
        if ($type === 'low_stock') {
            $totals = $rows->groupBy('medicine_id')->map(fn ($group) => (float) $group->sum('available_quantity'));
            $rows = $rows->filter(fn ($batch) => $totals[$batch->medicine_id] <= (float) ($batch->medicine?->reorder_level ?? 0));
        }

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'wb');
            $safe = static function (?string $value): string {
                $value = $value ?? '';

                return preg_match('/^[=+@\\-\\t\\r\\n]/u', $value) ? "'".$value : $value;
            };
            fputcsv($output, ['Medicine', 'Generic name', 'Strength', 'Code', 'Batch', 'Branch', 'Location', 'Available quantity', 'Purchase cost', 'Stock value', 'Sale price', 'Expiry date', 'Status'], ',', '"', '');
            foreach ($rows as $batch) {
                $medicine = $batch->medicine;
                fputcsv($output, [
                    $safe($medicine?->brand_name), $safe($medicine?->generic_name), $safe($medicine?->strength),
                    $safe($medicine?->medicine_code), $safe($batch->batch_number),
                    $safe($batch->location?->branch?->name), $safe($batch->location?->name),
                    $batch->available_quantity, $batch->purchase_cost,
                    (float) $batch->available_quantity * (float) $batch->purchase_cost,
                    $batch->sale_price, $batch->expires_at?->format('Y-m-d'), $safe($batch->status),
                ], ',', '"', '');
            }
            fclose($output);
        }, 'inventory-'.$type.'-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }
}
