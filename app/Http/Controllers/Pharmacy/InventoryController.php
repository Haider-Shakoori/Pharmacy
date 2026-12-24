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
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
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
        $perPage = (int) $request->query('per_page', 15);
        if (! in_array($perPage, [15, 25, 50, 100], true)) {
            $perPage = 15;
        }
        $batches = $this->filtered($request, $branch, $policy)
            ->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expires_at')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();

        $totals = null;
        $sellableTotals = null;
        if ($request->user()->hasPermission('accounting.manage')) {
            $totals = ProductBatch::query()
                ->when($branch->scoped($request), fn ($q) => $q->whereIn('stock_location_id', $branch->locations($request)->select('id')))
                ->where('available_quantity', '>', 0)
                ->selectRaw('COALESCE(SUM(available_quantity * purchase_cost), 0) AS stock_cost, COALESCE(SUM(available_quantity), 0) AS quantity, COUNT(*) AS batch_count')
                ->first();
            $sellableTotals = ProductBatch::query()
                ->when($branch->scoped($request), fn ($q) => $q->whereIn('stock_location_id', $branch->locations($request)->select('id')))
                ->where('available_quantity', '>', 0)
                ->where('status', 'active')
                ->whereNotNull('sale_price')
                ->whereHas('medicine', fn ($query) => $query->where('is_active', true))
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhereDate('expires_at', '>=', today()))
                ->selectRaw('COALESCE(SUM(available_quantity * sale_price), 0) AS selling_value, COALESCE(SUM(available_quantity * (sale_price - purchase_cost)), 0) AS potential_profit, COUNT(*) AS batch_count')
                ->first();
        }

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
            'sellableTotals' => $sellableTotals,
            'openingMedicines' => ! $branch->scoped($request) && $request->user()->hasPermission('inventory.adjust') && $request->user()->hasPermission('accounting.manage')
                ? Medicine::query()->where('is_active', true)->orderBy('brand_name')->get(['id', 'brand_name', 'medicine_code', 'strength'])
                : collect(),
        ]);
    }

    private function filtered(Request $request, WebBranchContext $branch, array $policy): Builder
    {
        $search = trim((string) $request->query('search'));
        $status = (string) $request->query('status');
        $expiry = (string) $request->query('expiry');
        $location = (string) $request->query('location');
        $eligibility = (string) $request->query('eligibility');
        $nearExpiryDate = today()->addDays((int) $policy['near_expiry_days']);
        if ($location !== '') {
            $branch->assertLocation($request, $location);
        }

        return ProductBatch::query()
            ->when($branch->scoped($request), fn ($q) => $q->whereIn('stock_location_id', $branch->locations($request)->select('id')))
            ->with(['medicine:id,medicine_code,brand_name,generic_name,strength,reorder_level,is_active', 'location.branch'])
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
                ->whereNotNull('sale_price')
                ->whereHas('medicine', fn ($medicine) => $medicine->where('is_active', true))
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhereDate('expires_at', '>=', today())))
            ->when($eligibility === 'blocked', fn ($query) => $query->where(fn ($query) => $query
                ->where('status', '!=', 'active')
                ->orWhere('available_quantity', '<=', 0)
                ->orWhereNull('sale_price')
                ->orWhereHas('medicine', fn ($medicine) => $medicine->where('is_active', false))
                ->orWhereDate('expires_at', '<', today())))
            ->when($eligibility === 'low_batch', fn ($query) => $query->where('available_quantity', '<=', $policy['low_stock_threshold']));
    }

    public function export(Request $request, WebBranchContext $branch, PharmacySettings $settings, TenantContext $tenantContext): StreamedResponse
    {
        $data = $request->validate(['type' => ['nullable', 'in:filtered,expired,low_stock']]);
        $type = $data['type'] ?? 'filtered';
        $query = $this->filtered($request, $branch, $settings->inventory($tenantContext->tenant()));
        if ($type === 'expired') {
            $query->whereDate('expires_at', '<', today())->where('available_quantity', '>', 0);
        }
        // Materialize a bounded authorized snapshot before the tenant context closes.
        $rows = $query->orderBy('id')->limit(20001)->get();
        abort_if($rows->count() > 20000, 422, __('inventory_import.row_limit'));
        if ($type === 'low_stock') {
            $low = $rows->groupBy('medicine_id')->filter(function ($batches): bool {
                $quantity = $batches->reduce(fn (BigDecimal $sum, ProductBatch $batch) => $sum->plus($batch->available_quantity), BigDecimal::zero());

                return $quantity->isLessThanOrEqualTo($batches->first()->medicine?->reorder_level ?? 0);
            })->keys();
            $rows = $rows->whereIn('medicine_id', $low);
        }
        $financial = $request->user()->hasPermission('accounting.manage');

        return response()->streamDownload(function () use ($rows, $financial): void {
            $output = fopen('php://output', 'wb');
            $safe = static function ($value): string {
                $value = (string) $value;

                return preg_match('/^[=+@\\-\\t\\r\\n]/u', $value) ? "'".$value : $value;
            };
            fputcsv($output, ['Medicine', 'Generic name', 'Strength', 'Code', 'Batch', 'Branch', 'Location', 'Available quantity', 'Purchase cost', 'Stock value', 'Sale price', 'Expiry date', 'Status'], ',', '"', '');
            foreach ($rows as $batch) {
                fputcsv($output, [
                    $safe($batch->medicine?->brand_name), $safe($batch->medicine?->generic_name),
                    $safe($batch->medicine?->strength), $safe($batch->medicine?->medicine_code),
                    $safe($batch->batch_number), $safe($batch->location?->branch?->name), $safe($batch->location?->name),
                    $batch->available_quantity, $financial ? $batch->purchase_cost : '',
                    $financial ? (string) BigDecimal::of($batch->available_quantity)->multipliedBy($batch->purchase_cost)->toScale(4, RoundingMode::HalfUp) : '',
                    $batch->sale_price, $batch->expires_at?->toDateString(), $safe($batch->status),
                ], ',', '"', '');
            }
            fclose($output);
        }, 'inventory-'.$type.'-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function template(Request $request, ImportInventoryStock $importer, WebBranchContext $branch): StreamedResponse
    {
        abort_unless($request->user()->hasPermission('inventory.adjust'), 403);
        $data = $request->validate(['stock_location_id' => ['required', 'ulid']]);
        $branch->assertLocation($request, $data['stock_location_id']);
        $location = StockLocation::query()->where('is_active', true)->findOrFail($data['stock_location_id']);
        $token = $importer->token($location);

        $medicines = Medicine::query()->where('is_active', true)->select(['id', 'medicine_code', 'brand_name', 'strength'])->orderBy('id')->limit(20001)->get();
        abort_if($medicines->count() > 20000, 422, __('inventory_import.row_limit'));

        return response()->streamDownload(function () use ($token, $medicines): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ImportInventoryStock::HEADERS, ',', '"', '');
            $safe = static function (?string $value): string {
                $value = $value ?? '';

                return preg_match('/^[=+@\-\t\r\n]/u', $value) ? "'".$value : $value;
            };
            foreach ($medicines as $medicine) {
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
}
