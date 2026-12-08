<?php

namespace App\Services\Inventory;

use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Services\DailyClosing\DailyClosingService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ImportInventoryStock
{
    public const HEADERS = ['medicine_id', 'medicine_code', 'brand_name', 'strength', 'batch_number', 'purchase_cost', 'sale_price', 'expires_at', 'quantity', 'import_token'];

    public function __construct(
        private readonly InventoryAdjustmentService $adjustments,
        private readonly DailyClosingService $closing,
    ) {}

    public function token(StockLocation $location): string
    {
        return Crypt::encryptString(json_encode([
            'tenant' => (string) tenant('id'), 'location' => $location->id,
            'template' => (string) Str::uuid(),
        ], JSON_THROW_ON_ERROR));
    }

    public function import(string $path, StockLocation $location, int $actor): array
    {
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            $this->fail(1, __('catalog_import.invalid_file'));
        }

        try {
            $header = fgetcsv($stream, 0, ',', '"', '');
            if (! is_array($header)) {
                $this->fail(1, __('catalog_import.invalid_header'));
            }
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
            if ($header !== self::HEADERS) {
                $this->fail(1, __('catalog_import.invalid_header'));
            }
            $rows = [];
            $seen = [];
            $number = 1;
            $template = null;
            $tokenCache = [];
            while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
                $number++;
                if ($number > 20001) {
                    $this->fail($number, __('inventory_import.row_limit'));
                }
                if (count($row) === 1 && blank($row[0])) {
                    continue;
                }
                if (count($row) !== count($header) || ! mb_check_encoding(implode('', $row), 'UTF-8')) {
                    $this->fail($number, __('catalog_import.invalid_row'));
                }
                $data = array_combine($header, array_map(fn ($v) => trim((string) $v) === '' ? null : trim((string) $v), $row));
                if ($data['quantity'] === null && $data['purchase_cost'] === null && $data['sale_price'] === null
                    && $data['batch_number'] === null && $data['expires_at'] === null) {
                    continue;
                }
                $validator = Validator::make($data, [
                    'medicine_id' => ['required', 'ulid'],
                    'batch_number' => ['nullable', 'string', 'max:100'],
                    'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4', 'max:999999999'],
                    'purchase_cost' => ['required', 'numeric', 'min:0', 'decimal:0,4', 'max:99999999'],
                    'sale_price' => ['required', 'numeric', 'min:0', 'decimal:0,4', 'max:99999999'],
                    'expires_at' => ['nullable', 'date_format:Y-m-d'],
                    'import_token' => ['required', 'string', 'max:2048'],
                ]);
                if ($validator->fails()) {
                    $this->fail($number, $validator->errors()->first());
                }
                try {
                    $payload = $tokenCache[$data['import_token']] ??= json_decode(Crypt::decryptString($data['import_token']), true, flags: JSON_THROW_ON_ERROR);
                } catch (\Exception) {
                    $this->fail($number, __('inventory_import.invalid_token'));
                }
                if (($payload['tenant'] ?? null) !== (string) tenant('id') || ($payload['location'] ?? null) !== $location->id
                    || ! is_string($payload['template'] ?? null) || ($template !== null && $template !== $payload['template'])) {
                    $this->fail($number, __('inventory_import.invalid_token'));
                }
                $template = $payload['template'];
                $identity = hash('sha256', json_encode([$template, $data['medicine_id'], mb_strtolower($data['batch_number'] ?? ''), $data['expires_at']], JSON_THROW_ON_ERROR));
                if (isset($seen[$identity])) {
                    $this->fail($number, __('inventory_import.duplicate_row'));
                }
                $seen[$identity] = true;
                $rows[$number] = [...$data, 'identity' => $identity];
            }
            if ($rows === []) {
                $this->fail(1, __('inventory_import.empty_stock'));
            }

            return DB::transaction(function () use ($rows, $location, $actor): array {
                $location = StockLocation::query()->where('is_active', true)->lockForUpdate()->findOrFail($location->id);
                if ($this->closing->salesBlocked($location, $this->closing->businessDate())) {
                    $this->fail(1, __('inventory_import.closed_day'));
                }
                $created = 0;
                $skipped = 0;
                $medicines = Medicine::query()->where('is_active', true)->whereIn('id', array_unique(array_column($rows, 'medicine_id')))->get()->keyBy('id');
                foreach ($rows as $number => $data) {
                    $medicine = $medicines->get($data['medicine_id']);
                    if (! $medicine) {
                        $this->fail($number, __('inventory_import.unknown_medicine'));
                    }
                    if ($medicine->expiry_tracking_required && $data['expires_at'] === null) {
                        $this->fail($number, __('inventory_import.expiry_required'));
                    }
                    $key = 'inventory-csv:'.$data['identity'];
                    $existing = StockMovement::query()->where('idempotency_key', $key)->with('batch')->first();
                    if ($existing) {
                        if ($existing->stock_location_id !== $location->id || $existing->medicine_id !== $medicine->id
                            || ! BigDecimal::of($existing->quantity_delta)->isEqualTo($data['quantity'])
                            || ! BigDecimal::of($existing->batch->purchase_cost)->isEqualTo($data['purchase_cost'])
                            || ! BigDecimal::of($existing->batch->sale_price)->isEqualTo($data['sale_price'])) {
                            $this->fail($number, __('inventory_import.changed_row'));
                        }
                        $skipped++;

                        continue;
                    }
                    $batch = ProductBatch::query()->create([
                        'medicine_id' => $medicine->id, 'branch_id' => $location->branch_id,
                        'stock_location_id' => $location->id, 'batch_number' => $data['batch_number'],
                        'batch_key' => $data['identity'], 'expires_at' => $data['expires_at'], 'status' => 'active',
                        'received_quantity' => $data['quantity'], 'available_quantity' => '0.0000',
                        'purchase_cost' => $data['purchase_cost'], 'sale_price' => $data['sale_price'],
                    ]);
                    $this->adjustments->post($batch, $data['quantity'], 'found_stock', 'Inventory CSV stock import', $actor, $key);
                    $created++;
                }

                return compact('created', 'skipped');
            }, 3);
        } finally {
            fclose($stream);
        }
    }

    private function fail(int $row, string $message): never
    {
        throw ValidationException::withMessages(['csv' => __('catalog_import.row_error', ['row' => $row, 'message' => $message])]);
    }
}
