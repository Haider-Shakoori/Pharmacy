<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\StockLocation;
use App\Services\Accounting\AccountingProvisioner;
use App\Services\Accounting\LedgerPostingService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OpeningStockService
{
    public function __construct(
        private readonly StockMovementService $movements,
        private readonly AccountingProvisioner $accounts,
        private readonly LedgerPostingService $ledger,
    ) {}

    public function create(array $input, int $actorId): ProductBatch
    {
        return DB::transaction(function () use ($input, $actorId): ProductBatch {
            $medicine = Medicine::query()->lockForUpdate()->findOrFail($input['medicine_id']);
            $location = StockLocation::query()->where('is_active', true)->whereHas('branch', fn ($q) => $q->where('is_active', true))->findOrFail($input['stock_location_id']);
            $expiry = $input['expires_at'] ?? null;
            $number = trim((string) $input['batch_number']);

            if ($number === '') {
                throw ValidationException::withMessages(['batch_number' => 'Batch number is required.']);
            }

            if ($medicine->expiry_tracking_required && ! $expiry) {
                throw ValidationException::withMessages(['expires_at' => 'Expiry date is required for this medicine.']);
            }

            $alreadyExists = ProductBatch::query()
                ->where('medicine_id', $medicine->id)
                ->where('stock_location_id', $location->id)
                ->where('batch_number', $number)
                ->when($expiry, fn ($query) => $query->whereDate('expires_at', $expiry), fn ($query) => $query->whereNull('expires_at'))
                ->exists();

            if ($alreadyExists) {
                throw ValidationException::withMessages(['batch_number' => 'This batch already exists at this location with the same expiry. Use a stock adjustment instead.']);
            }

            $key = 'OPEN-'.sha1($medicine->id.'|'.$location->id.'|'.$number.'|'.($expiry ?: 'none'));
            $quantity = BigDecimal::of((string) $input['quantity'])->toScale(4, RoundingMode::HalfUp);
            $cost = BigDecimal::of((string) $input['purchase_cost'])->toScale(4, RoundingMode::HalfUp);
            $salePrice = isset($input['sale_price']) && $input['sale_price'] !== ''
                ? BigDecimal::of((string) $input['sale_price'])->toScale(4, RoundingMode::HalfUp)
                : null;
            if (! $quantity->isPositive() || $cost->isNegative() || $salePrice?->isNegative()) {
                throw ValidationException::withMessages(['quantity' => 'Invalid opening stock quantity or price.']);
            }

            $batch = ProductBatch::query()->create([
                'medicine_id' => $medicine->id,
                'branch_id' => $location->branch_id,
                'stock_location_id' => $location->id,
                'batch_number' => $number,
                'batch_key' => $key,
                'expires_at' => $expiry,
                'status' => 'active',
                'received_quantity' => (string) $quantity,
                'available_quantity' => '0.0000',
                'purchase_cost' => (string) $cost,
                'sale_price' => $salePrice === null ? null : (string) $salePrice,
            ]);

            $this->movements->record(
                $batch, (string) $quantity, 'opening_balance', 'opening_stock', $batch->id,
                'opening-stock:'.$batch->id, $actorId, null,
                'Opening stock entered from the web inventory page', (string) $cost,
                ['source' => 'web_inventory'],
            );

            $value = $quantity->multipliedBy($cost)->toScale(4, RoundingMode::HalfUp);
            if ($value->isPositive()) {
                $amount = (string) $value;
                $this->ledger->post([
                    'business_date' => today()->toDateString(),
                    'occurred_at' => now(),
                    'currency' => 'AFN',
                    'source_type' => ProductBatch::class,
                    'source_id' => $batch->id,
                    'source_event' => 'opening_stock',
                    'source_number' => $number,
                    'idempotency_key' => 'accounting:opening-stock:'.$batch->id,
                    'description' => 'Opening stock: '.$medicine->brand_name.' / '.$number,
                    'posted_by' => $actorId,
                ], [
                    ['account' => $this->accounts->account('inventory'), 'stock_location_id' => $location->id,
                        'debit' => $amount, 'credit' => '0.0000', 'memo' => 'Opening inventory at purchase cost'],
                    ['account' => $this->accounts->account('owner_equity'), 'stock_location_id' => $location->id,
                        'debit' => '0.0000', 'credit' => $amount, 'memo' => 'Opening inventory equity offset'],
                ]);
            }

            return $batch->fresh();
        });
    }
}
