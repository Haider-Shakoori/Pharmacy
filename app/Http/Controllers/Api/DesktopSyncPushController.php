<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Branches\BranchSyncGateway;
use App\Services\Desktop\DesktopAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DesktopSyncPushController extends Controller
{
    public function __invoke(
        Request $request,
        DesktopAccessService $access,
        BranchSyncGateway $sync,
    ): JsonResponse {
        $validated = $request->validate([
            'events' => ['required', 'array', 'min:1', 'max:25'],
            'events.*.idempotency_key' => ['required', 'string', 'max:191', 'distinct:strict'],
            'events.*.event_type' => ['required', 'string', 'max:100'],
            'events.*.payload' => ['required', 'array'],
        ]);

        $context = $access->authenticate($request);

        if (! (bool) ($context->tenant->business?->desktop_cloud_sync_enabled ?? true)) {
            return response()->json([
                'message' => 'Live server synchronization is disabled by the platform.',
                'code' => 'desktop_sync_disabled',
            ], 409);
        }

        return response()->json([
            'data' => [
                'results' => $sync->push($context, $validated['events'], $request->header('X-Darmaltoon-Branch-Scope'), desktopPurchaseCommands: true),
            ],
            'server_time' => now()->toIso8601String(),
        ]);
    }
}
