<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\StoreInventoryAdjustmentRequest;
use App\Models\ProductBatch;
use App\Notifications\InventoryActivityNotification;
use App\Services\Alerts\InventoryActivityNotifier;
use App\Services\Branches\WebBranchContext;
use App\Services\Inventory\InventoryAdjustmentService;
use Illuminate\Http\RedirectResponse;

class InventoryAdjustmentController extends Controller
{
    public function store(
        StoreInventoryAdjustmentRequest $request,
        InventoryAdjustmentService $service,
        InventoryActivityNotifier $notifier,
        WebBranchContext $branch,
    ): RedirectResponse {
        $batch = ProductBatch::query()->findOrFail($request->validated('product_batch_id'));

        $branch->assertLocation($request, (string) $batch->stock_location_id);
        $adjustment = $service->post(
            $batch,
            (string) $request->validated('quantity_delta'),
            $request->validated('reason_code'),
            $request->validated('reason'),
            $request->user()->id,
        );

        $notifier->record($request->user(), new InventoryActivityNotification(
            'Inventory adjustment posted',
            'Adjustment '.$adjustment->number.' recorded for batch '.($batch->batch_number ?: $batch->id).'.',
            (string) $adjustment->id,
            'success',
            'adjustment_posted',
            ['number' => $adjustment->number, 'batch' => $batch->batch_number ?: $batch->id],
        ));

        return redirect()
            ->route('pharmacy.inventory.show', $batch)
            ->with('success', "Inventory adjustment {$adjustment->number} posted.");
    }
}
