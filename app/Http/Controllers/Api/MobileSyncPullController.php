<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Mobile\MobileAccessService;
use App\Services\Mobile\MobileSyncPullService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MobileSyncPullController extends Controller
{
    public function __invoke(
        Request $request,
        string $stream,
        MobileAccessService $access,
        MobileSyncPullService $sync,
    ): JsonResponse {
        $maxPageSize = (int) config('pharmacy.performance.sync_max_page_size', 250);
        $defaultPageSize = (int) config('pharmacy.performance.sync_page_size', 100);

        $validated = $request->validate([
            'cursor' => ['nullable', 'string', 'max:1000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.$maxPageSize],
            'replay_boundary' => ['nullable', 'boolean'],
        ]);

        $context = $access->authenticate($request);
        $required = match ($stream) {
            'sales', 'customer_settlements' => ['customers.manage', 'pos.sell', 'accounting.manage', 'reports.view'],
            'purchase_invoices', 'supplier_payments' => ['purchases.manage', 'purchases.pay', 'accounting.manage', 'reports.view'],
            'cashier_shifts' => ['pos.sell', 'daily_closing.perform', 'daily_closing.approve'],
            'daily_closings' => ['daily_closing.perform', 'daily_closing.approve', 'accounting.manage'],
            'expenses' => ['accounting.manage', 'reports.view'],
            'users', 'roles', 'permissions' => ['users.manage', 'roles.manage'],
            'inventory_adjustments', 'stock_movements' => ['inventory.manage', 'inventory.adjust', 'reports.view'],
            default => [],
        };
        abort_if($required !== [] && array_intersect($required, $context->permissions) === [], 403);
        $page = $sync->pull(
            $context,
            $stream,
            $validated['cursor'] ?? null,
            (int) ($validated['limit'] ?? $defaultPageSize),
            (bool) ($validated['replay_boundary'] ?? false),
        );

        return response()->json([
            'data' => $page,
            'server_time' => now()->toIso8601String(),
        ]);
    }
}
