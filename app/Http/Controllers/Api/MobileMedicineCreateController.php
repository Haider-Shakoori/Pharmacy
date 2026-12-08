<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Branches\BranchScopeService;
use App\Services\Mobile\MobileAccessService;
use App\Services\Mobile\MobileMedicineCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MobileMedicineCreateController extends Controller
{
    public function __invoke(Request $request, MobileAccessService $access, MobileMedicineCatalogService $catalog): JsonResponse
    {
        return $access->mutate($request, function ($context) use ($request, $catalog): JsonResponse {
            abort_unless(in_array('medicines.manage', $context->permissions, true), 403);
            $operation = function () use ($request, $catalog, $context): JsonResponse {
                abort_unless(app(BranchScopeService::class)->forUser($context->userId)['mode'] === 'all', 403);
                $medicine = $catalog->create($request->all());

                return response()->json(['data' => ['id' => $medicine->id]], 201);
            };

            return tenancy()->initialized && (string) tenancy()->tenant->id === (string) $context->tenant->id
                ? $operation()
                : $context->tenant->run($operation);
        });
    }
}
