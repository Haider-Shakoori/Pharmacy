<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Desktop\DesktopAccessService;
use App\Services\Mobile\MobileAccessService;
use App\Services\Mobile\NativePurchaseReturnService;
use App\Services\Sync\SyncAccessContext;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class NativePurchasePreviewController extends Controller
{
    public function mobile(Request $request, MobileAccessService $access, NativePurchaseReturnService $returns, TenantContext $tenancy): JsonResponse
    {
        abort_unless(config('pharmacy.native_purchase_return_v1') === true
            && config('pharmacy.branch_management.mobile_operations') === true
            && config('pharmacy.branch_management.mobile_offline_grants') === true
            && $access->usesReleasedProtocol($request), 409);

        return $this->preview($request, $access->authenticate($request), $returns, $tenancy);
    }

    public function desktop(Request $request, DesktopAccessService $access, NativePurchaseReturnService $returns, TenantContext $tenancy): JsonResponse
    {
        abort_unless(config('pharmacy.native_purchase_return_v1') === true
            && config('pharmacy.native_desktop_purchase_commands') === true
            && config('pharmacy.branch_management.desktop_offline_grants') === true, 409);
        $context = $access->authenticate($request);
        abort_unless((bool) ($context->tenant->business?->desktop_cloud_sync_enabled ?? true), 409);

        return $this->preview($request, $context, $returns, $tenancy);
    }

    private function preview(Request $request, SyncAccessContext $context, NativePurchaseReturnService $returns, TenantContext $tenancy): JsonResponse
    {
        $revision = $request->header('X-Darmaltoon-Branch-Scope');
        abort_unless(is_string($revision) && preg_match('/^[a-f0-9]{64}$/D', $revision) === 1, 409);
        $data = $tenancy->run($context->tenant, fn (): array => $returns->preview($context, [
            ...$request->all(),
            'actor_id' => (string) $context->userId,
            'scope_revision' => $revision,
        ]));

        return response()->json(['data' => $data])->header('Cache-Control', 'no-store, private');
    }
}
