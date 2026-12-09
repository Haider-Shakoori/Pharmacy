<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Branches\BranchSyncGateway;
use App\Services\Mobile\MobileAccessService;
use App\Services\Mobile\RejectedReleasedSyncEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MobileSyncPushController extends Controller
{
    public function __invoke(
        Request $request,
        MobileAccessService $access,
        BranchSyncGateway $sync,
    ): JsonResponse {
        $validated = $request->validate([
            'events' => ['required', 'array', 'min:1', 'max:25'],
            'events.*.idempotency_key' => ['required', 'string', 'max:191', 'distinct:strict'],
            'events.*.event_type' => ['required', 'string', 'max:100'],
            'events.*.payload' => ['required', 'array'],
        ]);

        $revision = $request->header('X-Darmaltoon-Branch-Scope');
        if ($access->usesReleasedProtocol($request)) {
            $results = [];
            foreach ($validated['events'] as $event) {
                try {
                    $results[] = $access->mutate($request,
                        function ($context) use ($sync, $event, $revision): array {
                            $result = $sync->push($context, [$event], $revision, releasedMobile: true)[0];
                            if (($result['status'] ?? null) !== 'accepted') {
                                throw new RejectedReleasedSyncEvent($result);
                            }

                            return $result;
                        });
                } catch (RejectedReleasedSyncEvent $exception) {
                    $results[] = $exception->result;
                }
            }
        } else {
            $results = $sync->push($access->authenticate($request), $validated['events'], $revision);
        }

        return response()->json([
            'data' => [
                'results' => $results,
            ],
            'server_time' => now()->toIso8601String(),
        ]);
    }
}
