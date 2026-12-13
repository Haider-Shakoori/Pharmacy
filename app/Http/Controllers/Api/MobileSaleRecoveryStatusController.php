<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Branches\BranchSyncGateway;
use App\Services\Mobile\MobileAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MobileSaleRecoveryStatusController extends Controller
{
    public function __invoke(Request $request, MobileAccessService $access, BranchSyncGateway $sync): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:191'],
            'stock_location_id' => ['required', 'string', 'max:191'],
        ]);

        $status = $access->mutate($request, function ($context) use ($request, $validated, $sync): array {
            abort_unless(in_array('pos.sell', $context->permissions, true), 403);

            return $sync->saleRecoveryStatus(
                $context,
                $validated['idempotency_key'],
                $validated['stock_location_id'],
                $request->header('X-Darmaltoon-Branch-Scope'),
            );
        });

        return response()->json(['data' => $status, 'server_time' => now()->toIso8601String()])
            ->header('Cache-Control', 'no-store');
    }
}
