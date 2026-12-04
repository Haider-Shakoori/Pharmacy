<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Mobile\MobileAccessService;
use App\Services\Mobile\MobileMedicineCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MobileMedicineCreateController extends Controller
{
    public function __invoke(Request $request, MobileAccessService $access, MobileMedicineCatalogService $catalog): JsonResponse
    {
        $context = $access->authenticate($request);
        abort_unless(in_array('medicines.manage', $context->permissions, true), 403);
        return $context->tenant->run(function () use ($request, $catalog): JsonResponse {
            $medicine = $catalog->create($request->all());
            return response()->json(['data' => ['id' => $medicine->id]], 201);
        });
    }
}
