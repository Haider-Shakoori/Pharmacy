<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\StorePosSaleRequest;
use App\Models\Customer;
use App\Models\Medicine;
use App\Models\Sale;
use App\Services\Branches\WebBranchContext;
use App\Services\Sales\PosSaleService;
use App\Services\Settings\PharmacySettings;
use App\Support\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PosController extends Controller
{
    public function index(PharmacySettings $settings, TenantContext $tenantContext, Request $request, WebBranchContext $branch): View
    {
        $sales = $settings->sales($tenantContext->tenant());
        $showAvailableMedicines = (bool) $sales['show_available_medicines'];

        return view($showAvailableMedicines ? 'pharmacy.pos.grid' : 'pharmacy.pos.index', [
            'locations' => $branch->locations($request)->with('branch:id,name')->where('is_active', true)->orderByDesc('is_default')->orderBy('name')->get(),
            'customers' => Customer::query()->where('is_active', true)->orderBy('name')->limit(500)->get(),
            'recentSales' => Sale::query()->whereIn('stock_location_id', $branch->locations($request)->select('id'))->with('customer:id,name')->where('status', 'completed')->latest('completed_at')->limit(10)->get(),
            'showProfitInCheckout' => $request->user()->branch_access_mode === 'all' && ($settings->dailyClosing($tenantContext->tenant())['show_profit_in_checkout'] ?? false),
            'allowCreditSales' => $request->user()->branch_access_mode === 'all' && $sales['allow_credit_sales'],
            'showAvailableMedicines' => $showAvailableMedicines,
            'allowWalkInTotalOverride' => $sales['allow_walk_in_total_override'],
        ]);
    }

    public function invoices(Request $request, WebBranchContext $branch): View
    {
        $search = trim((string) $request->query('search'));
        $from = (string) $request->query('from', today()->subDays(30)->toDateString());
        $to = (string) $request->query('to', today()->toDateString());
        $paymentStatus = (string) $request->query('payment_status');

        $query = Sale::query()->whereIn('stock_location_id', $branch->locations($request)->select('id'))
            ->with(['customer:id,name,phone', 'cashier:id,name', 'location:id,name', 'lines:id,sale_id,line_total,cost_total'])
            ->where('status', 'completed')
            ->whereDate('business_date', '>=', $from)
            ->whereDate('business_date', '<=', $to)
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('sale_number', 'like', "%{$search}%")
                ->orWhereHas('customer', fn ($customer) => $customer
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%"))))
            ->when($paymentStatus !== '', fn ($query) => $query->where('payment_status', $paymentStatus));

        return view('pharmacy.pos.invoices', [
            'sales' => $query->clone()->latest('completed_at')->paginate(config('pharmacy.performance.default_page_size'))->withQueryString(),
            'summary' => [
                'count' => $query->clone()->count(),
                'total' => (string) ($query->clone()->sum('grand_total') ?? 0),
                'due' => (string) ($query->clone()->sum('due_total') ?? 0),
            ],
            'search' => $search,
            'from' => $from,
            'to' => $to,
            'paymentStatus' => $paymentStatus,
        ]);
    }

    public function search(Request $request, TenantContext $tenantContext, PharmacySettings $settings, WebBranchContext $branch): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'location' => ['required', 'string', 'exists:stock_locations,id'],
        ]);

        abort_unless($branch->locations($request)->whereKey($validated['location'])->exists(), 403);
        $search = trim((string) ($validated['q'] ?? ''));
        $browse = $settings->sales($tenantContext->tenant())['show_available_medicines'];
        if ($search === '' && ! $browse) {
            return response()->json(['data' => [], 'has_more' => false]);
        }
        $locationId = $validated['location'];

        $medicines = Medicine::query()
            ->where('is_active', true)
            ->when($search !== '', fn ($query) => $this->matchMedicineSearch($query, $search))
            ->whereHas('batches', fn ($query) => $query
                ->where('stock_location_id', $locationId)
                ->where('status', 'active')
                ->where('available_quantity', '>', 0)
                ->whereNotNull('sale_price')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhereDate('expires_at', '>=', today())))
            ->with(['batches' => fn ($query) => $query
                ->where('stock_location_id', $locationId)
                ->where('status', 'active')
                ->where('available_quantity', '>', 0)
                ->whereNotNull('sale_price')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhereDate('expires_at', '>=', today()))
                ->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END')
                ->orderBy('expires_at')
                ->orderBy('created_at')])
            ->when($search !== '', fn ($query) => $query->orderByRaw(
                'CASE WHEN barcode = ? OR LOWER(medicine_code) = ? THEN 0 ELSE 1 END',
                [$search, mb_strtolower($search)]
            ))
            ->orderBy('brand_name')
            ->orderBy('id')
            ->simplePaginate($browse ? 30 : 20);

        // If a medicine cannot be sold, explain why instead of displaying
        // an unhelpful "no match" for expired, recalled or held stock.
        $warnings = collect();
        if ($search !== '' && $medicines->isEmpty()) {
            $blocked = Medicine::query()->where('is_active', true)
                ->where(fn ($query) => $this->matchMedicineSearch($query, $search))
                ->whereHas('batches', fn ($query) => $query->where('stock_location_id', $locationId)
                    ->where('available_quantity', '>', 0))
                ->with(['batches' => fn ($query) => $query->where('stock_location_id', $locationId)
                    ->where('available_quantity', '>', 0)
                    ->select('id', 'medicine_id', 'status', 'expires_at')])
                ->limit(8)->get();
            $warnings = $blocked->map(function (Medicine $medicine): array {
                $batches = $medicine->batches;
                $status = collect(['recalled', 'quarantined', 'damaged'])
                    ->first(fn ($status) => $batches->contains('status', $status));
                if (! $status && $batches->contains(fn ($batch) => $batch->expires_at?->isBefore(today()))) {
                    $status = 'expired';
                }

                return [
                    'medicine' => $medicine->brand_name,
                    'status' => $status ?? 'unavailable',
                ];
            });
        }

        return response()->json([
            'warnings' => $warnings->values(),
            'has_more' => $browse && $medicines->hasMorePages(),
            'data' => $medicines->getCollection()->map(function (Medicine $medicine) use ($request): array {
                $stock = $medicine->batches->reduce(
                    fn (BigDecimal $carry, $batch) => $carry->plus(BigDecimal::of($batch->available_quantity)),
                    BigDecimal::zero(),
                );

                $batchPrices = $medicine->batches->pluck('sale_price')->filter()->map(fn ($price) => (float) $price);

                return [
                    'id' => $medicine->id,
                    'code' => $medicine->medicine_code,
                    'barcode' => $medicine->barcode,
                    'name' => $medicine->brand_name,
                    'generic_name' => $medicine->generic_name,
                    'strength' => $medicine->strength,
                    'sale_unit' => $medicine->sale_unit,
                    'price' => $medicine->batches->first()?->sale_price,
                    'price_min' => $batchPrices->min(),
                    'price_max' => $batchPrices->max(),
                    'available' => (string) $stock,
                    'prescription_required' => $medicine->prescription_required,
                    'batches' => $medicine->batches->map(fn ($batch) => [
                        'id' => $batch->id,
                        'batch_number' => $batch->batch_number,
                        'available' => (string) $batch->available_quantity,
                        'sale_price' => (string) $batch->sale_price,
                        'purchase_cost' => $request->user()->branch_access_mode === 'all' ? (string) $batch->purchase_cost : null,
                        'expires_at' => $batch->expires_at?->toDateString(),
                    ])->values(),
                ];
            })->values(),
        ]);
    }

    private function matchMedicineSearch($query, string $search): void
    {
        $tokens = preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $query->where(function ($match) use ($search, $tokens): void {
            $match->where('barcode', $search)
                ->orWhere(function ($words) use ($tokens): void {
                    foreach ($tokens as $token) {
                        $pattern = '%'.mb_strtolower($token).'%';
                        $words->where(function ($word) use ($pattern): void {
                            $word->whereRaw('LOWER(medicine_code) LIKE ?', [$pattern])
                                ->orWhereRaw('LOWER(brand_name) LIKE ?', [$pattern])
                                ->orWhereRaw('LOWER(generic_name) LIKE ?', [$pattern])
                                ->orWhereRaw('LOWER(strength) LIKE ?', [$pattern]);
                        });
                    }
                });
        });
    }

    /**
     * Read-only confirmation for a browser sale whose response was interrupted.
     * Only this authenticated cashier's completed sales are returned. No offline
     * queue is implied; the browser stores idempotency keys, never sale details.
     */
    public function webStatus(Request $request, WebBranchContext $branch): JsonResponse
    {
        $data = $request->validate([
            'keys' => ['sometimes', 'array', 'max:20'],
            'keys.*' => ['required', 'string', 'max:191'],
        ]);
        $keys = array_values(array_unique($data['keys'] ?? []));
        $confirmed = count($keys) ? Sale::query()->whereIn('stock_location_id', $branch->locations($request)->select('id'))
            ->where('created_by', $request->user()->id)
            ->where('status', 'completed')
            ->whereIn('idempotency_key', $keys)
            ->get(['id', 'idempotency_key', 'sale_number'])
            ->map(fn (Sale $sale) => [
                'key' => $sale->idempotency_key,
                'sale_number' => $sale->sale_number,
                'receipt_url' => route('pharmacy.pos.receipt', $sale),
            ])->values()->all() : [];

        return response()->json([
            'data' => [
                'connected' => true,
                'queue_scope' => 'unconfirmed_browser_sales',
                'confirmed' => $confirmed,
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function store(StorePosSaleRequest $request, PosSaleService $sales, WebBranchContext $branch): JsonResponse
    {
        abort_if(str_starts_with($request->validated('idempotency_key'), 'held:'), 422, 'Use the held invoice checkout endpoint.');
        $data = $request->validated();
        abort_unless($branch->locations($request)->whereKey($data['stock_location_id'])->exists(), 403);
        $data['_strict_branch_scope'] = true;
        $data['_branch_no_credit'] = $request->user()->branch_access_mode === 'assigned';
        $sale = $sales->checkout($request->user(), $data, requireWebPrescriptionReview: true);

        return response()->json([
            'sale_id' => $sale->id,
            'sale_number' => $sale->sale_number,
            'receipt_url' => route('pharmacy.pos.receipt', $sale),
        ], 201);
    }

    public function receipt(Sale $sale, Request $request, WebBranchContext $branch): View
    {
        abort_unless($branch->locations($request)->whereKey($sale->stock_location_id)->exists(), 403);
        abort_unless($sale->status === 'completed', 404);

        return view('pharmacy.pos.receipt', [
            'sale' => $sale->load(['lines.allocations.batch', 'lines.returnLines.saleReturn', 'payments', 'customer', 'location.branch', 'cashier:id,name']),
        ]);
    }
}
