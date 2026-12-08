<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BranchStockTransfer extends Model
{
    use HasUlids;

    protected $fillable = ['source_location_id', 'destination_location_id', 'status', 'created_by', 'notes'];

    public function source(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'source_location_id');
    }

    public function destination(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'destination_location_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BranchStockTransferLine::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(BranchStockTransferEvent::class);
    }
}
