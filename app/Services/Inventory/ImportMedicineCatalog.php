<?php

namespace App\Services\Inventory;

use App\Models\Medicine;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ImportMedicineCatalog
{
    public const HEADERS = ['brand_name', 'generic_name', 'strength', 'dosage_form', 'medicine_code', 'barcode', 'purchase_unit', 'sale_unit', 'units_per_purchase_unit', 'prescription_required'];

    public function import(string $path): array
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
                || array_diff($header, self::HEADERS)) {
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
                $rows[$number] = $validator->validated();
            }

            if ($errors !== []) {
                throw ValidationException::withMessages(['csv' => array_slice($errors, 0, 30)]);
            }
            if ($rows === []) {
                throw ValidationException::withMessages(['csv' => __('catalog_import.empty_file')]);
            }

            return DB::transaction(function () use ($rows): array {
                $created = 0;
                $skipped = 0;
                foreach ($rows as $number => $data) {
                    $explicit = filled($data['medicine_code'] ?? null);
                    $identity = array_map(fn ($key) => mb_strtolower(trim((string) ($data[$key] ?? ''))), ['brand_name', 'generic_name', 'strength', 'dosage_form']);
                    $data['medicine_code'] ??= 'CSV-'.substr(hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)), 0, 32);
                    $byCode = Medicine::query()->where('medicine_code', $data['medicine_code'])->first();
                    $byBarcode = filled($data['barcode'] ?? null) ? Medicine::query()->where('barcode', $data['barcode'])->first() : null;
                    if ($byCode || $byBarcode) {
                        $existing = $byCode ?? $byBarcode;
                        $existingIdentity = array_map(fn ($key) => mb_strtolower(trim((string) $existing->$key)), ['brand_name', 'generic_name', 'strength', 'dosage_form']);
                        if (($byCode && $byBarcode && $byCode->id !== $byBarcode->id)
                            || $existingIdentity !== $identity
                            || ($explicit && $existing->medicine_code !== $data['medicine_code'])
                            || (filled($data['barcode'] ?? null) && $existing->barcode !== $data['barcode'])) {
                            throw ValidationException::withMessages(['csv' => __('catalog_import.row_error', ['row' => $number, 'message' => __('catalog_import.conflict')])]);
                        }
                        $skipped++;

                        continue;
                    }
                    if (! $explicit) {
                        $match = Medicine::query()->where('brand_name', $data['brand_name']);
                        foreach (['generic_name', 'strength', 'dosage_form'] as $key) {
                            $value = $data[$key] ?? null;
                            $value === null ? $match->where(fn ($q) => $q->whereNull($key)->orWhere($key, '')) : $match->where($key, $value);
                        }
                        if ($match->exists()) {
                            if (filled($data['barcode'] ?? null)) {
                                throw ValidationException::withMessages(['csv' => __('catalog_import.row_error', ['row' => $number, 'message' => __('catalog_import.conflict')])]);
                            }
                            $skipped++;

                            continue;
                        }
                    }
                    try {
                        Medicine::query()->create($data);
                    } catch (UniqueConstraintViolationException $exception) {
                        throw ValidationException::withMessages(['csv' => __('catalog_import.row_error', ['row' => $number, 'message' => __('catalog_import.conflict')])]);
                    }
                    $created++;
                }

                return compact('created', 'skipped');
            }, 3);
        } finally {
            fclose($stream);
        }
    }
}
