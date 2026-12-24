<?php

namespace App\Services\Inventory;

use App\Models\Medicine;
use App\Models\StockLocation;
use App\Services\DailyClosing\DailyClosingService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ImportMedicineCatalog
{
    public const HEADERS = ['brand_name', 'generic_name', 'strength', 'dosage_form', 'medicine_code', 'barcode', 'purchase_unit', 'sale_unit', 'units_per_purchase_unit', 'prescription_required'];

    public const TEMPLATE_HEADERS = ['brand_name', 'strength', 'quantity', 'purchase_cost', 'sale_price', 'expires_at', 'batch_number'];

    private const STOCK_HEADERS = ['quantity', 'purchase_cost', 'sale_price', 'expires_at', 'batch_number'];

    public function import(string $path, ?StockLocation $location = null, ?int $actor = null): array
    {
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw ValidationException::withMessages(['csv' => __('catalog_import.invalid_file')]);
        }

        try {
            $header = fgetcsv($stream, 0, ',', '"', '');
            if (! is_array($header)) {
                throw ValidationException::withMessages(['csv' => __('catalog_import.invalid_header')]);
            }
            $header = array_map(fn ($v) => strtolower(trim((string) $v)), $header);
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
            if (! in_array('brand_name', $header, true) || count($header) !== count(array_unique($header))
                || array_diff($header, [...self::HEADERS, ...self::STOCK_HEADERS])) {
                throw ValidationException::withMessages(['csv' => __('catalog_import.invalid_header')]);
            }

            $rows = [];
            $number = 1;
            $errors = [];
            while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
                $number++;
                if ($number > 5001) {
                    throw ValidationException::withMessages(['csv' => __('catalog_import.row_limit')]);
                }
                if (count($row) === 1 && blank($row[0])) {
                    continue;
                }
                if (count($row) !== count($header) || ! mb_check_encoding(implode('', $row), 'UTF-8')) {
                    $errors[] = __('catalog_import.row_error', ['row' => $number, 'message' => __('catalog_import.invalid_row')]);

                    continue;
                }
                $data = array_combine($header, array_map(fn ($v) => trim((string) $v) === '' ? null : trim((string) $v), $row));
                $stock = array_intersect_key($data, array_flip(self::STOCK_HEADERS));
                $data = array_diff_key($data, $stock);
                $hasStock = count(array_filter($stock, fn ($value) => $value !== null)) > 0;
                if ($hasStock) {
                    if ($location === null || $actor === null) {
                        $errors[] = __('catalog_import.row_error', ['row' => $number, 'message' => __('catalog_import.stock_confirmation')]);

                        continue;
                    }
                    $stockValidator = Validator::make($stock, [
                        'quantity' => ['required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,4'],
                        'purchase_cost' => ['required', 'numeric', 'min:0', 'max:99999999', 'decimal:0,4'],
                        'sale_price' => ['nullable', 'numeric', 'min:0', 'max:99999999', 'decimal:0,4'],
                        'expires_at' => ['nullable', 'date_format:Y-m-d'],
                        'batch_number' => ['required', 'string', 'max:100'],
                    ]);
                    if ($stockValidator->fails()) {
                        $errors[] = __('catalog_import.row_error', ['row' => $number, 'message' => $stockValidator->errors()->first()]);

                        continue;
                    }
                }
                $data['purchase_unit'] ??= 'pack';
                $data['sale_unit'] ??= 'unit';
                $data['units_per_purchase_unit'] ??= '1';
                $flag = strtolower((string) ($data['prescription_required'] ?? '0'));
                if (in_array($flag, ['yes', 'true', '1'], true)) {
                    $data['prescription_required'] = true;
                } elseif (in_array($flag, ['no', 'false', '0'], true)) {
                    $data['prescription_required'] = false;
                }
                $validator = Validator::make($data, [
                    'brand_name' => ['required', 'string', 'max:180'],
                    'generic_name' => ['nullable', 'string', 'max:180'],
                    'strength' => ['nullable', 'string', 'max:100'],
                    'dosage_form' => ['nullable', 'string', 'max:80'],
                    'medicine_code' => ['nullable', 'string', 'max:80'],
                    'barcode' => ['nullable', 'string', 'max:120'],
                    'purchase_unit' => ['required', 'string', 'max:50'],
                    'sale_unit' => ['required', 'string', 'max:50'],
                    'units_per_purchase_unit' => ['required', 'numeric', 'gt:0', 'decimal:0,4', 'max:99999999'],
                    'prescription_required' => ['required', 'boolean'],
                ]);
                if ($validator->fails()) {
                    $errors[] = __('catalog_import.row_error', ['row' => $number, 'message' => $validator->errors()->first()]);

                    continue;
                }
                $rows[$number] = ['medicine' => $validator->validated(), 'stock' => $hasStock ? $stockValidator->validated() : null, 'simple' => array_diff($header, self::TEMPLATE_HEADERS) === []];
            }

            if ($errors !== []) {
                throw ValidationException::withMessages(['csv' => array_slice($errors, 0, 30)]);
            }
            if ($rows === []) {
                throw ValidationException::withMessages(['csv' => __('catalog_import.empty_file')]);
            }

            return DB::transaction(function () use ($rows, $location, $actor): array {
                $created = 0;
                $skipped = 0;
                $stock_created = 0;
                if (count(array_filter(array_column($rows, 'stock'))) > 0) {
                    $location = StockLocation::query()->where('is_active', true)
                        ->whereHas('branch', fn ($query) => $query->where('is_active', true))
                        ->lockForUpdate()->findOrFail($location->id);
                    $closing = app(DailyClosingService::class);
                    if ($closing->salesBlocked($location, $closing->businessDate())) {
                        $this->fail(1, __('inventory_import.closed_day'));
                    }
                }
                foreach ($rows as $number => $row) {
                    $data = $row['medicine'];
                    $stock = $row['stock'];
                    $explicit = filled($data['medicine_code'] ?? null);
                    $identity = $this->identity($data);
                    $data['medicine_code'] ??= 'CSV-'.substr(hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)), 0, 32);
                    $byCode = Medicine::query()->where('medicine_code', $data['medicine_code'])->first();
                    $byBarcode = filled($data['barcode'] ?? null) ? Medicine::query()->where('barcode', $data['barcode'])->first() : null;
                    $medicine = $byCode ?? $byBarcode;
                    if ($medicine) {
                        if (($byCode && $byBarcode && $byCode->id !== $byBarcode->id)
                            || $this->identity($medicine->getAttributes()) !== $identity
                            || ($explicit && $medicine->medicine_code !== $data['medicine_code'])
                            || (filled($data['barcode'] ?? null) && $medicine->barcode !== $data['barcode'])) {
                            $this->fail($number, __('catalog_import.conflict'));
                        }
                    } elseif (! $explicit) {
                        $match = Medicine::query()->where('brand_name', $data['brand_name']);
                        foreach (['generic_name', 'strength', 'dosage_form'] as $key) {
                            $value = $data[$key] ?? null;
                            if ($row['simple'] && $value === null) {
                                continue;
                            }
                            $value === null ? $match->where(fn ($q) => $q->whereNull($key)->orWhere($key, '')) : $match->where($key, $value);
                        }
                        $matches = $match->limit(2)->get();
                        if ($matches->isNotEmpty()) {
                            if (filled($data['barcode'] ?? null) || (($stock !== null || $row['simple']) && $matches->count() !== 1)) {
                                $this->fail($number, __('catalog_import.conflict'));
                            }
                            $medicine = $matches->first();
                        }
                    }
                    if ($medicine === null) {
                        try {
                            $medicine = Medicine::query()->create($data);
                        } catch (UniqueConstraintViolationException $exception) {
                            $this->fail($number, __('catalog_import.conflict'));
                        }
                        $created++;
                    } else {
                        $skipped++;
                    }
                    if ($stock !== null) {
                        if (! $medicine->is_active) {
                            $this->fail($number, __('inventory_import.unknown_medicine'));
                        }
                        try {
                            app(OpeningStockService::class)->create([
                                ...$stock,
                                'medicine_id' => $medicine->id,
                                'stock_location_id' => $location->id,
                            ], $actor);
                        } catch (ValidationException $exception) {
                            $this->fail($number, $exception->validator->errors()->first());
                        } catch (UniqueConstraintViolationException $exception) {
                            $this->fail($number, __('catalog_import.duplicate_stock'));
                        }
                        $stock_created++;
                    }
                }

                return $stock_created > 0 ? compact('created', 'skipped', 'stock_created') : compact('created', 'skipped');
            }, 3);
        } finally {
            fclose($stream);
        }
    }

    private function identity(array $data): array
    {
        return array_map(fn ($key) => mb_strtolower(trim((string) ($data[$key] ?? ''))), ['brand_name', 'generic_name', 'strength', 'dosage_form']);
    }

    private function fail(int $row, string $message): never
    {
        throw ValidationException::withMessages(['csv' => __('catalog_import.row_error', ['row' => $row, 'message' => $message])]);
    }
}
