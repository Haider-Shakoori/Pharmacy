<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\StorePosSaleRequest;
use App\Models\Customer;
use App\Models\Medicine;
use App\Models\Sale;
use App\Models\StockLocation;
use App\Services\Branches\WebBranchContext;
use App\Services\Sales\PosSaleService;
use App\Services\Settings\PharmacySettings;
use App\Support\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class HeldPosInvoiceController extends Controller
{
    private function owned(Request $request)
    {
        $query = DB::table('held_pos_invoices')->where('cashier_id', $request->user()->id);
        $query->whereIn('stock_location_id', app(WebBranchContext::class)->locations($request)->select('stock_locations.id'));

        return $query;
    }

    public function index(Request $request): JsonResponse
    {
        $rows = $this->owned($request)->whereNull('completed_sale_id')->orderByDesc('updated_at')->limit(100)->get();

        return response()->json(['data' => $rows->map(function ($row) {
            $payload = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);

            return [
                'id' => $row->id,
                'version' => $row->version,
                'updated_at' => $row->updated_at,
                'customer' => isset($payload['customer_id']) ? Customer::query()->whereKey($payload['customer_id'])->value('name') : null,
                'count' => count($payload['lines']),
                'total' => $payload['estimated_total'],
            ];
        })])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, PharmacySettings $settings, TenantContext $context): JsonResponse
    {
        $rules = (new StorePosSaleRequest)->rules();
        foreach (array_keys($rules) as $key) {
            if (in_array($key, ['idempotency_key', 'prescription_reviewed'], true) || str_starts_with($key, 'payments')) {
                unset($rules[$key]);
            }
        }
        $rules['lines.*.medicine_id'][] = 'distinct';
        $rules['id'] = ['required', 'uuid'];
        $rules['version'] = ['required', 'integer', 'min:0'];
        $rules['estimated_total'] = ['required', 'numeric', 'min:0', 'max:999999999999'];
        $data = $request->validate($rules);
        abort_unless(app(WebBranchContext::class)->locations($request)->whereKey($data['stock_location_id'])->exists(), 403);
        $this->checkPermissions($request, $data, $settings, $context);
        $id = $data['id'];
        $version = (int) $data['version'];
        unset($data['id'], $data['version']);

        return DB::transaction(function () use ($request, $id, $version, $data) {
            $row = $this->owned($request)->where('id', $id)->lockForUpdate()->first();
            if ($row) {
                abort_unless($data['stock_location_id'] === $row->stock_location_id, 422, 'Held stock location changed.');
                abort_if($row->completed_sale_id !== null, 409, 'Invoice already completed.');
                // An exact retry after a lost response must not create another draft.
                if ((int) $row->version === $version + 1 && json_decode($row->payload, true) == $data) {
                    return response()->json(['id' => $id, 'version' => $row->version]);
                }
                abort_unless((int) $row->version === $version, 409, 'Held invoice has changed. Refresh it.');
                $this->owned($request)->where('id', $id)->update([
                    'payload' => json_encode($data, JSON_THROW_ON_ERROR),
                    'stock_location_id' => $data['stock_location_id'],
                    'version' => $version + 1,
                    'updated_at' => now(),
                ]);
            } else {
                abort_unless($version === 0, 409, 'Held invoice no longer exists.');
                abort_if(DB::table('held_pos_invoices')->where('id', $id)->exists(), 409);
                abort_if($this->owned($request)->whereNull('completed_sale_id')->count() >= 100, 422, 'Resume an existing held invoice first.');
                DB::table('held_pos_invoices')->insert([
                    'id' => $id,
                    'cashier_id' => $request->user()->id,
                    'stock_location_id' => $data['stock_location_id'],
                    'payload' => json_encode($data, JSON_THROW_ON_ERROR),
                    'version' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return response()->json(['id' => $id, 'version' => $version + 1]);
        });
    }

    public function resume(Request $request, string $invoice, PharmacySettings $settings, TenantContext $context): JsonResponse
    {
        $row = $this->owned($request)->where('id', $invoice)->whereNull('completed_sale_id')->first();
        abort_if(! $row, 404);
        $data = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->checkPermissions($request, $data, $settings, $context);
        abort_unless(StockLocation::query()->whereKey($row->stock_location_id)->where('is_active', true)->exists(), 422, 'Stock location unavailable.');
        abort_if(isset($data['customer_id']) && ! Customer::query()->whereKey($data['customer_id'])->where('is_active', true)->exists(), 422, 'Customer unavailable.');
        $ids = array_column($data['lines'], 'medicine_id');
        $medicines = Medicine::query()->whereIn('id', $ids)->where('is_active', true)
            ->with(['batches' => fn ($query) => $query->where('stock_location_id', $row->stock_location_id)
                ->where('status', 'active')->where('available_quantity', '>', 0)->whereNotNull('sale_price')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhereDate('expires_at', '>=', today()))
                ->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END')->orderBy('expires_at')->orderBy('created_at')->orderBy('id')])
            ->get()->keyBy('id');
        $cart = [];
        foreach ($data['lines'] as $line) {
            $medicine = $medicines->get($line['medicine_id']);
            $available = $medicine?->batches->reduce(fn ($sum, $batch) => $sum->plus((string) $batch->available_quantity), BigDecimal::zero()) ?? BigDecimal::zero();
            abort_if(! $medicine || $available->isLessThan((string) $line['quantity']), 422, 'A held medicine is unavailable or has insufficient stock.');
            $cart[] = [
                'id' => $medicine->id, 'code' => $medicine->medicine_code, 'barcode' => $medicine->barcode,
                'name' => $medicine->brand_name, 'generic_name' => $medicine->generic_name, 'strength' => $medicine->strength,
                'sale_unit' => $medicine->sale_unit, 'available' => (string) $available, 'prescription_required' => $medicine->prescription_required,
                'price' => $medicine->batches->first()->sale_price,
                'quantity' => $line['quantity'], 'override_price' => $line['override_price'] ?? false,
                'unit_price' => $line['unit_price'] ?? null, 'discount_amount' => $line['discount_amount'] ?? 0,
                'batches' => $medicine->batches->map(fn ($batch) => [
                    'id' => $batch->id, 'batch_number' => $batch->batch_number, 'available' => (string) $batch->available_quantity,
                    'sale_price' => (string) $batch->sale_price, 'purchase_cost' => $request->user()->branch_access_mode === 'all' ? (string) $batch->purchase_cost : null,
                    'expires_at' => $batch->expires_at?->toDateString(),
                ])->values(),
            ];
        }

        return response()->json(['id' => $row->id, 'version' => $row->version, 'draft' => $data, 'cart' => $cart])->header('Cache-Control', 'no-store');
    }

    public function checkout(StorePosSaleRequest $request, string $invoice, PosSaleService $sales): JsonResponse
    {
        abort_unless(app(WebBranchContext::class)->locations($request)->whereKey($request->validated('stock_location_id'))->exists(), 403);
        $version = $request->validate(['held_version' => ['required', 'integer', 'min:1']])['held_version'];

        return DB::transaction(function () use ($request, $invoice, $version, $sales) {
            $row = $this->owned($request)->where('id', $invoice)->lockForUpdate()->first();
            abort_if(! $row, 404);
            $data = $request->validated();
            abort_unless($data['idempotency_key'] === 'held:'.$invoice, 422, 'Invalid held checkout key.');
            abort_unless($data['stock_location_id'] === $row->stock_location_id, 422, 'Held stock location changed.');
            if ($row->completed_sale_id) {
                $sale = Sale::query()->whereKey($row->completed_sale_id)->where('created_by', $request->user()->id)->where('stock_location_id', $row->stock_location_id)->where('status', 'completed')->firstOrFail();
            } else {
                abort_unless((int) $row->version === (int) $version, 409, 'Held invoice changed; resume the latest draft.');
                $data['_strict_branch_scope'] = true;
                $data['_branch_no_credit'] = $request->user()->branch_access_mode === 'assigned';
                $sale = $sales->checkout($request->user(), $data, requireWebPrescriptionReview: true);
                abort_unless((string) $sale->created_by === (string) $request->user()->id, 409, 'Checkout key already used.');
                $this->owned($request)->where('id', $invoice)->update(['completed_sale_id' => $sale->id, 'updated_at' => now()]);
            }

            return response()->json(['sale_id' => $sale->id, 'sale_number' => $sale->sale_number, 'receipt_url' => route('pharmacy.pos.receipt', $sale)], 201);
        });
    }

    private function checkPermissions(Request $request, array $data, PharmacySettings $settings, TenantContext $context): void
    {
        foreach ($data['lines'] as $line) {
            abort_if(($line['override_price'] ?? false) && ! $request->user()->hasPermission('pos.price_override'), 403);
            abort_if(BigDecimal::of((string) ($line['discount_amount'] ?? 0))->isPositive() && ! $request->user()->hasPermission('pos.discount'), 403);
        }
        abort_if(isset($data['walk_in_total']) && (isset($data['customer_id']) || ! $request->user()->hasPermission('pos.price_override') || ! $settings->sales($context->tenant())['allow_walk_in_total_override']), 403);
    }
}
