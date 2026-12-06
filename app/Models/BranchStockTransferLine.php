<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BranchStockTransferLine extends Model
{
    use HasUlids;

    protected $fillable = ['source_batch_id', 'destination_batch_id', 'quantity', 'received_quantity', 'batch_snapshot'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'received_quantity' => 'decimal:4', 'batch_snapshot' => 'array'];
    }

    public function sourceBatch(): BelongsTo
    {
        return $this->belongsTo(ProductBatch::class, 'source_batch_id');
    }
}
