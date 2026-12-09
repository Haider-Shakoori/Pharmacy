<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class BranchStockTransferEvent extends Model
{
    use HasUlids;

    protected $fillable = ['actor_id', 'action', 'idempotency_key', 'request_hash', 'payload'];

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }
}
