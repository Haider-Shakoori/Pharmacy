<?php

namespace App\Services\Mobile;

use App\Models\InventoryAdjustment;
use App\Models\ProductBatch;
use App\Models\StockMovement;
use App\Services\Inventory\InventoryAdjustmentService;
use App\Services\Sync\SyncAccessContext;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MobileExpiredStockService
{
    public function __construct(private readonly InventoryAdjustmentService $adjustments) {}

    public function writeOff(SyncAccessContext $context, string $key, array $payload): InventoryAdjustment
    {
        abort_unless(in_array('inventory.adjust', $context->permissions, true), 403);
        $data = Validator::make($payload, [
            'idempotency_key' => ['required', 'uuid', Rule::in([$key])],
            'actor_id' => ['required', 'string', Rule::in([(string) $context->userId])],
            'batch_id' => ['required', 'string', 'max:64'],
            'stock_location_id' => ['required', 'string', 'max:64'],
            'quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
            'reason' => ['required', 'string', 'max:500'],
        ])->validate();

        return $context->tenant->run(fn () => DB::transaction(function () use ($context, $key, $data): InventoryAdjustment {
            $batch = ProductBatch::query()->where('stock_location_id', $data['stock_location_id'])->lockForUpdate()->findOrFail($data['batch_id']);
            $delta = BigDecimal::of($data['quantity'])->negated();
            $existing = StockMovement::query()->where('idempotency_key', $key)->first();
            if ($existing) {
                abort_unless((string) $existing->product_batch_id === (string) $batch->id
                    && $existing->source_type === InventoryAdjustment::class
                    && (int) $existing->actor_id === $context->userId
                    && $existing->reason === $data['reason']
                    && ($existing->metadata['reason_code'] ?? null) === 'expired_write_off'
                    && BigDecimal::of($existing->quantity_delta)->isEqualTo($delta), 409);

                return InventoryAdjustment::query()->findOrFail($existing->source_id);
            }
            if (! $batch->isExpired() || $batch->status === 'recalled'
                || ! BigDecimal::of($batch->available_quantity)->isEqualTo(BigDecimal::of($data['quantity']))) {
                throw ValidationException::withMessages(['batch_id' => 'Expired batch quantity or status has changed; refresh and review.']);
            }

            return $this->adjustments->post($batch, (string) $delta, 'expired_write_off', $data['reason'], $context->userId, $key);
        }));
    }
}
