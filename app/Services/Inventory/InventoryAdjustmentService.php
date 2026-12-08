<?php

namespace App\Services\Inventory;

use App\Models\InventoryAdjustment;
use App\Models\ProductBatch;
use App\Models\StockMovement;
use App\Services\Accounting\OperationalAccountingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InventoryAdjustmentService
{
    public function __construct(
        private readonly StockMovementService $movements,
        private readonly OperationalAccountingService $accounting,
    ) {}

    public function post(
        ProductBatch $batch,
        string $quantityDelta,
        string $reasonCode,
        string $reason,
        int $userId,
        ?string $idempotencyKey = null,
        ?string $desktopBranchRequestDigest = null,
    ): InventoryAdjustment {
        if ($desktopBranchRequestDigest !== null && preg_match('/\A[a-f0-9]{64}\z/', $desktopBranchRequestDigest) !== 1) {
            throw new \InvalidArgumentException('The trusted desktop branch request digest is malformed.');
        }

        return DB::transaction(function () use ($batch, $quantityDelta, $reasonCode, $reason, $userId, $idempotencyKey, $desktopBranchRequestDigest): InventoryAdjustment {
            $locked = ProductBatch::query()->lockForUpdate()->findOrFail($batch->id);

            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                $existingMovement = StockMovement::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingMovement !== null) {
                    return InventoryAdjustment::query()
                        ->with('lines')
                        ->findOrFail($existingMovement->source_id);
                }
            }

            if ($locked->status === 'recalled') {
                throw ValidationException::withMessages([
                    'product_batch_id' => 'Recalled stock cannot be adjusted until its status is reviewed.',
                ]);
            }

            $adjustment = InventoryAdjustment::query()->create([
                'number' => 'ADJ-'.now()->format('Ymd').'-'.Str::upper(Str::ulid()->toBase32()),
                'stock_location_id' => $locked->stock_location_id,
                'reason_code' => $reasonCode,
                'status' => 'draft',
                'notes' => $reason,
                'created_by' => $userId,
            ]);

            $line = $adjustment->lines()->create([
                'product_batch_id' => $locked->id,
                'quantity_delta' => $quantityDelta,
                'reason' => $reason,
            ]);

            $this->movements->record(
                $locked,
                $quantityDelta,
                'adjustment',
                InventoryAdjustment::class,
                $adjustment->id,
                $idempotencyKey ?: "adjustment:{$adjustment->id}:{$line->id}",
                $userId,
                $line->id,
                $reason,
                $locked->purchase_cost,
                $desktopBranchRequestDigest === null
                    ? ['reason_code' => $reasonCode]
                    : ['reason_code' => $reasonCode, 'desktop_branch_request_sha256' => $desktopBranchRequestDigest],
            );

            $adjustment->update([
                'status' => 'posted',
                'posted_by' => $userId,
                'posted_at' => now(),
            ]);

            $this->accounting->postInventoryAdjustment($adjustment->fresh(['lines.batch']));

            return $adjustment->fresh(['lines']);
        });
    }
}
