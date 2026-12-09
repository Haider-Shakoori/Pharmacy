<?php

namespace App\Services\Branches;

use App\Models\BranchStockTransferLine;
use App\Models\ProductBatch;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class BranchInventoryValuation
{
    /** Current physical and in-transit stock, not a historical valuation. */
    public function values(?array $locationIds = null): array
    {
        $physical = BigDecimal::zero();
        $transit = BigDecimal::zero();
        $unvalued = 0;
        $batches = ProductBatch::query()->where('available_quantity', '>', 0)
            ->when($locationIds !== null, fn ($q) => $q->whereIn('stock_location_id', $locationIds));
        foreach ($batches->select(['id', 'available_quantity', 'purchase_cost'])->lazyById(500) as $batch) {
            $physical = $physical->plus(BigDecimal::of($batch->available_quantity)->multipliedBy($batch->purchase_cost));
        }
        // Assign goods in transit to the sending location exactly once.
        // Received quantities are already part of the physical destination stock.
        $lines = BranchStockTransferLine::query()
            ->join('branch_stock_transfers as t', 't.id', '=', 'branch_stock_transfer_lines.branch_stock_transfer_id')
            ->whereIn('t.status', ['in_transit', 'partially_received'])
            ->when($locationIds !== null, fn ($q) => $q->whereIn('t.source_location_id', $locationIds))
            ->select('branch_stock_transfer_lines.*');
        foreach ($lines->lazyById(500, 'branch_stock_transfer_lines.id', 'id') as $line) {
            $remaining = BigDecimal::of($line->quantity)->minus($line->received_quantity);
            if (! $remaining->isPositive()) {
                continue;
            }
            if (! isset($line->batch_snapshot['purchase_cost'])) {
                $unvalued++;

                continue;
            }
            $transit = $transit->plus($remaining->multipliedBy($line->batch_snapshot['purchase_cost']));
        }

        return [
            'physical_stock_value' => $this->decimal($physical),
            'in_transit_value' => $this->decimal($transit),
            'total_stock_value' => $this->decimal($physical->plus($transit)),
            'unvalued_transfer_lines' => $unvalued,
        ];
    }

    private function decimal(BigDecimal $value): string
    {
        return (string) $value->toScale(4, RoundingMode::HalfUp);
    }
}
