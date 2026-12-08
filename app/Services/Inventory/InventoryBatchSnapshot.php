<?php

namespace App\Services\Inventory;

use App\Models\ProductBatch;

final class InventoryBatchSnapshot
{
    public static function forBatch(ProductBatch $row): array
    {
        return [
            'id' => $row->id,
            'medicine_id' => $row->medicine_id,
            'supplier_id' => $row->supplier_id,
            'purchase_order_id' => $row->purchase_order_id,
            'goods_receipt_id' => $row->goods_receipt_id,
            'branch_id' => $row->branch_id,
            'stock_location_id' => $row->stock_location_id,
            'batch_number' => $row->batch_number ?? '',
            'batch_key' => $row->batch_key,
            'manufactured_at' => $row->manufactured_at?->toDateString(),
            'expires_at' => $row->expires_at?->toDateString(),
            'available_quantity' => (string) $row->available_quantity,
            'received_quantity' => (string) $row->received_quantity,
            'sale_price' => $row->sale_price === null
                ? null
                : (string) $row->sale_price,
            'purchase_cost' => (string) $row->purchase_cost,
            'status' => $row->status,
            'last_movement_at' => $row->last_movement_at?->toISOString(),
            'is_deleted' => false,
            'server_created_at' => $row->created_at->toISOString(),
            'server_updated_at' => $row->updated_at->toISOString(),
        ];
    }
}
