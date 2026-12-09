<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Desktop\DesktopAccessService;
use App\Services\Inventory\NativeCsvImportService;
use App\Services\Mobile\MobileAccessService;
use App\Services\Sync\SyncAccessContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class NativeCsvController extends Controller
{
    public function desktopTemplate(Request $request, DesktopAccessService $access, NativeCsvImportService $csv): JsonResponse
    {
        return $this->template($request, $this->desktop($request, $access), $csv);
    }

    public function desktopImport(Request $request, DesktopAccessService $access, NativeCsvImportService $csv): JsonResponse
    {
        return $this->import($request, $this->desktop($request, $access), $csv);
    }

    public function mobileTemplate(Request $request, MobileAccessService $access, NativeCsvImportService $csv): JsonResponse
    {
        $this->mobileGate($request, $access);

        return $this->template($request, $access->authenticate($request), $csv);
    }

    public function mobileImport(Request $request, MobileAccessService $access, NativeCsvImportService $csv): JsonResponse
    {
        $this->mobileGate($request, $access);

        return $access->mutate($request, fn ($context) => $this->import($request, $context, $csv));
    }

    private function mobileGate(Request $request, MobileAccessService $access): void
    {
        abort_unless(config('pharmacy.native_csv_import_v1') === true
            && config('pharmacy.branch_management.mobile_operations') === true
            && config('pharmacy.branch_management.mobile_offline_grants') === true
            && $access->usesReleasedProtocol($request), 409);
    }

    private function desktop(Request $request, DesktopAccessService $access): SyncAccessContext
    {
        abort_unless(config('pharmacy.native_csv_import_v1') === true
            && config('pharmacy.native_desktop_purchase_commands') === true
            && config('pharmacy.branch_management.desktop_offline_grants') === true, 409);
        $context = $access->authenticate($request);
        abort_unless((bool) ($context->tenant->business?->desktop_cloud_sync_enabled ?? true), 409);

        return $context;
    }

    private function revision(Request $request): string
    {
        $revision = $request->header('X-Darmaltoon-Branch-Scope');
        abort_unless(is_string($revision) && preg_match('/^[a-f0-9]{64}$/D', $revision) === 1, 409);

        return $revision;
    }

    private function template(Request $request, SyncAccessContext $context, NativeCsvImportService $csv): JsonResponse
    {
        $data = $request->validate(['kind' => ['required', Rule::in(['medicines', 'inventory'])], 'location_id' => ['nullable', 'ulid']]);

        return response()->json(['data' => $csv->template($context, $this->revision($request), $data['kind'], $data['location_id'] ?? null)])
            ->header('Cache-Control', 'no-store, private');
    }

    private function import(Request $request, SyncAccessContext $context, NativeCsvImportService $csv): JsonResponse
    {
        return response()->json(['data' => $csv->import($context, $this->revision($request), $request->all())])
            ->header('Cache-Control', 'no-store, private');
    }
}
