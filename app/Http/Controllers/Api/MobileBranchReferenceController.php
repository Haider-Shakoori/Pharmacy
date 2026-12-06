<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\GoodsReceipt;
use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\Supplier;
use App\Services\Branches\BranchScopeService;
use App\Services\DailyClosing\DailyClosingService;
use App\Services\Mobile\MobileAccessContext;
use App\Services\Mobile\MobileAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Online exact-location references for the staged command forms. */
final class MobileBranchReferenceController extends Controller
{
    public function __invoke(Request $request, string $branch, string $kind, MobileAccessService $access, BranchScopeService $scopes, DailyClosingService $closing): JsonResponse
    {
        abort_unless(config('pharmacy.branch_management.mobile_operations') === true
            && config('pharmacy.branch_management.mobile_offline_grants') === true
            && config('pharmacy.branch_management.mobile_extended_transactions') === true, 404);
        abort_unless($access->usesReleasedProtocol($request), 403);
        $input = $request->validate([
            'location' => ['required', 'ulid'],
            'id' => ['nullable', 'ulid'],
            'after' => ['nullable', 'ulid'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        abort_if(isset($input['id']) && isset($input['after']), 422);

        $data = $access->mutate($request, function (MobileAccessContext $context) use ($request, $branch, $kind, $input, $scopes, $closing): array {
            $authorize = function () use ($request, $branch, $kind, $input, $scopes, $context): array {
                $scope = $scopes->forUser($context->userId);
                $revision = $request->header('X-Darmaltoon-Branch-Scope');
                $permissions = $scope['permissions'];
                $authorized = match ($kind) {
                    'suppliers' => in_array('purchases.manage', $permissions, true),
                    'medicines' => array_intersect(['purchases.manage', 'pos.sell'], $permissions) !== [],
                    'customers' => in_array('pos.sell', $permissions, true),
                    'orders' => array_intersect(['purchases.manage', 'purchases.approve', 'inventory.manage'], $permissions) !== [],
                    'receipts' => array_intersect(['purchases.manage', 'inventory.manage'], $permissions) !== [],
                    'invoices' => in_array('purchases.manage', $permissions, true),
                    'sales' => in_array('returns.manage', $permissions, true)
                        || array_diff(['customers.manage', 'pos.sell'], $permissions) === [],
                    'batches' => in_array('inventory.adjust', $permissions, true),
                    default => false,
                };
                abort_unless($authorized && is_string($revision) && hash_equals($scope['revision'], $revision)
                    && in_array($branch, $scope['branch_ids'], true)
                    && collect($scope['locations'])->contains(fn ($row) => $row['id'] === $input['location'] && $row['branch_id'] === $branch), 403);

                return $scope;
            };
            $scope = $authorize();
            [$query, $columns, $search] = $this->referenceQuery($kind, $input['location'], $branch);
            if (isset($input['id'])) {
                $query->whereKey($input['id']);
            } elseif (isset($input['after'])) {
                $query->where('id', '>', $input['after']);
            }
            if (filled($input['q'] ?? null)) {
                $query->where($search, 'like', '%'.$input['q'].'%');
            }
            $rows = $query->orderBy('id')->limit(51)->get($columns);
            $more = $rows->count() > 50;
            $rows = $rows->take(50);
            $records = $rows->map(function ($row) use ($kind, $input): array {
                $data = $row->toArray();
                if (! in_array($kind, ['suppliers', 'medicines', 'customers'], true)) {
                    $data['stock_location_id'] = $input['location'];
                }
                if (isset($input['id']) && in_array($kind, ['orders', 'sales'], true)) {
                    $fields = $kind === 'orders'
                        ? ['id', 'purchase_order_id', 'medicine_id', 'description', 'ordered_quantity', 'received_quantity', 'unit_cost']
                        : ['id', 'sale_id', 'medicine_id', 'description', 'quantity', 'unit_price', 'line_total'];
                    $lines = $row->lines()->orderBy('id')->limit(251)->get($fields);
                    abort_if($lines->count() > 250, 422, 'Record exceeds mobile detail limit.');
                    $data['lines'] = $lines->toArray();
                }

                return $data;
            })->values()->all();
            $authorize();

            return [
                'branch_id' => $branch, 'location_id' => $input['location'], 'scope_revision' => $scope['revision'],
                'kind' => $kind, 'business_date' => $closing->businessDate(), 'rows' => $records,
                'next' => $more ? $rows->last()->id : null,
            ];
        });

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    /** @return array{Builder, list<string>, string} */
    private function referenceQuery(string $kind, string $location, string $branch): array
    {
        return match ($kind) {
            'customers' => [Customer::query()->where('is_active', true), ['id', 'name'], 'name'],
            'suppliers' => [Supplier::query()->where('is_active', true), ['id', 'name', 'code'], 'name'],
            'medicines' => [Medicine::query()->where('is_active', true), ['id', 'brand_name', 'strength'], 'brand_name'],
            'orders' => [PurchaseOrder::query()->where('stock_location_id', $location),
                ['id', 'stock_location_id', 'supplier_id', 'number', 'status', 'grand_total', 'currency'], 'number'],
            'receipts' => [GoodsReceipt::query()->where('stock_location_id', $location)
                ->whereHas('purchaseOrder', fn ($query) => $query->where('stock_location_id', $location)),
                ['id', 'stock_location_id', 'purchase_order_id', 'supplier_id', 'receipt_number', 'status'], 'receipt_number'],
            'invoices' => [PurchaseInvoice::query()->whereHas('goodsReceipt', fn ($query) => $query
                ->where('stock_location_id', $location)->where('status', 'posted')),
                ['id', 'goods_receipt_id', 'purchase_order_id', 'supplier_id', 'invoice_number', 'status', 'currency', 'balance_due'], 'invoice_number'],
            'sales' => [Sale::query()->where('stock_location_id', $location)->where('status', 'completed'),
                ['id', 'stock_location_id', 'sale_number', 'customer_id', 'currency', 'due_total', 'grand_total', 'payment_status'], 'sale_number'],
            'batches' => [ProductBatch::query()->where('stock_location_id', $location)->where('branch_id', $branch),
                ['id', 'stock_location_id', 'branch_id', 'medicine_id', 'batch_number', 'status', 'available_quantity', 'purchase_cost', 'expires_at', 'goods_receipt_id', 'supplier_id'], 'batch_number'],
            default => abort(404),
        };
    }
}
