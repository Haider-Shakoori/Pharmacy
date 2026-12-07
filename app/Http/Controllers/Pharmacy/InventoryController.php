<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\StockLocation;
use App\Services\Access\BranchAccess;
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
    ): View {
        $search = trim((string) $request->query('search'));
        $status = (string) $request->query('status');
        $expiry = (string) $request->query('expiry');
        $location = (string) $request->query('location');
        $eligibility = (string) $request->query('eligibility');
        $policy = $settings->inventory($tenantContext->tenant());
        $nearExpiryDate = today()->addDays((int) $policy['near_expiry_days']);

        if ($location !== '') {
            BranchAccess::demand($request->user(), $location);
        }
        $batches = BranchAccess::scope(ProductBatch::query(), $request->user())
            ->with(['medicine:id,brand_name,generic_name,strength,reorder_level', 'location.branch'])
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
            ->paginate(config('pharmacy.performance.default_page_size'))
            ->withQueryString();

        return view('pharmacy.inventory.index', [
            'batches' => $batches,
            'locations' => BranchAccess::locations($request->user())->with('branch')->where('is_active', true)->orderBy('name')->get(),
            'search' => $search,
            'status' => $status,
            'expiry' => $expiry,
            'location' => $location,
            'eligibility' => $eligibility,
            'policy' => $policy,
        ]);
    }

    public function template(Request $request, ImportInventoryStock $importer): StreamedResponse
    {
        abort_unless($request->user()->hasPermission('inventory.adjust'), 403);
        $data = $request->validate(['stock_location_id' => ['required', 'ulid']]);
        BranchAccess::demand($request->user(), $data['stock_location_id']);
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

    public function import(Request $request, ImportInventoryStock $importer): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('inventory.adjust') && $request->user()->hasPermission('accounting.manage'), 403);
        $data = $request->validate([
            'stock_location_id' => ['required', 'ulid'],
            'csv' => ['required', 'file', 'extensions:csv', 'max:20480'],
            'confirm_add_stock' => ['accepted'],
        ]);
        BranchAccess::demand($request->user(), $data['stock_location_id']);
        $location = StockLocation::query()->where('is_active', true)->findOrFail($data['stock_location_id']);
        $result = $importer->import($request->file('csv')->getRealPath(), $location, $request->user()->id);

        return back()->with('success', __('inventory_import.success', $result));
    }

    public function show(ProductBatch $productBatch): View
    {
        BranchAccess::demand(auth()->user(), $productBatch->stock_location_id);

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
