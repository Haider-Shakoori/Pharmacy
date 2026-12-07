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
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\View\View;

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
        $perPage = (int) $request->query('per_page', 15);
        if (! in_array($perPage, [15, 25, 50, 100], true)) {
            $perPage = 15;
        }

        // Portfolio totals are deliberately unfiltered: filters only change the table.
        $totals = BranchAccess::scope(ProductBatch::query(), $request->user())->selectRaw(
            "COALESCE(SUM(CASE WHEN available_quantity > 0 THEN available_quantity * purchase_cost ELSE 0 END), 0) AS stock_cost, "
            ."COALESCE(SUM(CASE WHEN status = 'active' AND available_quantity > 0 AND sale_price IS NOT NULL AND (expires_at IS NULL OR expires_at >= ?) THEN available_quantity * purchase_cost ELSE 0 END), 0) AS sellable_cost, "
            ."COALESCE(SUM(CASE WHEN status = 'active' AND available_quantity > 0 AND sale_price IS NOT NULL AND (expires_at IS NULL OR expires_at >= ?) THEN available_quantity * COALESCE(sale_price, 0) ELSE 0 END), 0) AS sellable_value, "
            ."COALESCE(SUM(CASE WHEN available_quantity > 0 THEN available_quantity ELSE 0 END), 0) AS quantity, "
            ."SUM(CASE WHEN available_quantity > 0 THEN 1 ELSE 0 END) AS on_hand_batches, "
            ."SUM(CASE WHEN status = 'active' AND available_quantity > 0 AND sale_price IS NOT NULL AND (expires_at IS NULL OR expires_at >= ?) THEN 1 ELSE 0 END) AS sellable_batches",
            [today()->toDateString(), today()->toDateString(), today()->toDateString()],
        )->first();

        if ($location !== '') {
            BranchAccess::demand($request->user(), $location);
        }
        $batches = BranchAccess::scope(ProductBatch::query(), $request->user())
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
            'locations' => BranchAccess::locations($request->user())->with('branch')->where('is_active', true)->orderBy('name')->get(),
            'search' => $search,
            'status' => $status,
            'expiry' => $expiry,
            'location' => $location,
            'eligibility' => $eligibility,
            'policy' => $policy,
            'perPage' => $perPage,
            'totals' => $totals,
            'medicines' => \App\Models\Medicine::query()->where('is_active', true)->orderBy('brand_name')->get(['id', 'medicine_code', 'brand_name']),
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

    public function export(Request $request): StreamedResponse
    {
        $type=(string)$request->query('type','filtered');
        $q=BranchAccess::scope(ProductBatch::query(), $request->user())->with(['medicine','location.branch']);
        if ($request->filled('location')) { BranchAccess::demand($request->user(), $request->query('location')); }
        if($type==='expired') $q->whereDate('expires_at','<',today())->where('available_quantity','>',0);
        if($request->filled('search')) {$x=$request->query('search');$q->where(function($w)use($x){$w->where('batch_number','like',"%$x%")->orWhereHas('medicine',fn($m)=>$m->where('brand_name','like',"%$x%")->orWhere('medicine_code','like',"%$x%"));});}
        if($request->filled('status')) $q->where('status',$request->query('status'));
        if($request->query('expiry')==='expired') $q->whereDate('expires_at','<',today());
        if($request->filled('location')) $q->where('stock_location_id',$request->query('location'));
        $rows=$q->orderBy('expires_at')->get();
        if($type==='low_stock'){$t=$rows->groupBy('medicine_id')->map(fn($r)=>(float)$r->sum('available_quantity'));$rows=$rows->filter(fn($b)=>$t[$b->medicine_id]<=(float)($b->medicine?->reorder_level??0));}
        return response()->streamDownload(function()use($rows){$o=fopen('php://output','wb');fputcsv($o,['Medicine','Generic name','Strength','Code','Batch','Branch','Location','Available quantity','Purchase cost','Stock value','Sale price','Expiry date','Status']);foreach($rows as $b){$m=$b->medicine;fputcsv($o,[$m?->brand_name,$m?->generic_name,$m?->strength,$m?->medicine_code,$b->batch_number,$b->location?->branch?->name,$b->location?->name,$b->available_quantity,$b->purchase_cost,(float)$b->available_quantity*(float)$b->purchase_cost,$b->sale_price,optional($b->expires_at)->format('Y-m-d'),$b->status]);}fclose($o);},'inventory-'.$type.'-'.now()->format('Ymd-His').'.csv',['Content-Type'=>'text/csv']);
    }
}
