<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Branches\BranchScopeService;
use App\Services\Branches\DesktopBranchOfflineGrant;
use App\Services\DailyClosing\BusinessDateResolver;
use App\Services\Desktop\DesktopAccessService;
use App\Services\Mobile\MobileAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class BranchScopeController extends Controller
{
    public function web(Request $request, BranchScopeService $scope): JsonResponse
    {
        abort_unless($request->user()?->is_active, 403);

        return $this->preview($scope->forUser((int) $request->user()->getAuthIdentifier()));
    }

    public function mobile(Request $request, MobileAccessService $access, BranchScopeService $scope): JsonResponse
    {
        return $this->preview($scope->forSession($access->authenticate($request)));
    }

    public function desktop(Request $request, DesktopAccessService $access, BranchScopeService $scope, DesktopBranchOfflineGrant $offline): JsonResponse
    {
        $session = $access->authenticate($request);
        if (! (bool) ($session->tenant->business?->desktop_cloud_sync_enabled ?? true)) {
            return response()->json([
                'message' => 'Live server synchronization is disabled by the platform.',
                'code' => 'desktop_sync_disabled',
            ], 409);
        }

        $lease = $request->header('X-Darmaltoon-Activation-Lease');
        if (config('pharmacy.branch_management.desktop_offline_grants') === true && is_string($lease) && $lease !== '') {
            return $this->preview($offline->issue($session, (string) $request->bearerToken(), $lease));
        }

        return $this->preview([
            ...$scope->forSession($session),
            'native_csv_import_v1' => config('pharmacy.native_csv_import_v1') === true
                && config('pharmacy.native_desktop_purchase_commands') === true,
            'native_purchase_return_v1' => config('pharmacy.native_desktop_purchase_commands') === true
                && config('pharmacy.native_purchase_return_v1') === true
                && config('pharmacy.branch_management.desktop_offline_grants') === true,
            'native_purchase_correction_v1' => config('pharmacy.native_desktop_purchase_commands') === true
                && config('pharmacy.native_purchase_correction_v1') === true
                && config('pharmacy.branch_management.desktop_offline_grants') === true,
            'business_date' => app(BusinessDateResolver::class)->resolve($session->tenant),
        ]);
    }

    private function preview(array $scope): JsonResponse
    {
        return response()->json(['data' => $scope, 'server_time' => now()->toIso8601String()])
            ->header('Cache-Control', 'no-store, private');
    }
}
