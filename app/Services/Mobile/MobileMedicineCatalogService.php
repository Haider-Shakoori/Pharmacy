<?php

namespace App\Services\Mobile;

use App\Models\Medicine;
use App\Services\Sync\SyncAccessContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MobileMedicineCatalogService
{
    public function create(array $payload): Medicine
    {
        $data = Validator::make($payload, [
            'pharmacist_approved' => ['required', 'accepted'],
            'medicine_code' => ['required', 'string', 'max:80', Rule::unique('medicines', 'medicine_code')],
            'brand_name' => ['required', 'string', 'max:180'],
            'barcode' => ['nullable', 'string', 'max:120', Rule::unique('medicines', 'barcode')],
            'purchase_unit' => ['required', 'string', 'max:50'],
            'sale_unit' => ['required', 'string', 'max:50'],
            'units_per_purchase_unit' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'reorder_level' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'prescription_required' => ['required', 'boolean'],
            'batch_tracking_required' => ['required', 'boolean'],
            'expiry_tracking_required' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
            'generic_name' => ['nullable', 'string', 'max:180'],
            'strength' => ['nullable', 'string', 'max:100'],
            'dosage_form' => ['nullable', 'string', 'max:80'],
        ])->validate();

        $brand = trim($data['brand_name']);
        $barcode = trim((string) ($data['barcode'] ?? ''));
        $data['barcode'] = $barcode === '' ? null : $barcode;
        $duplicate = Medicine::query()->where(function ($query) use ($brand, $barcode): void {
            $query->whereRaw('LOWER(TRIM(brand_name)) = ?', [mb_strtolower($brand)]);
            if ($barcode !== '') {
                $query->orWhere('barcode', $barcode);
            }
        })->exists();
        if ($brand === '' || $duplicate) {
            throw ValidationException::withMessages(['brand_name' => 'Brand name is empty or already exists.']);
        }

        unset($data['pharmacist_approved']);
        $data['brand_name'] = $brand;
        try {
            $medicine = DB::transaction(fn () => Medicine::query()->create($data));
        } catch (UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages([
                'medicine_code' => 'Medicine code or barcode already exists.',
            ]);
        }

        return $medicine;
    }

    public function createFromRequest(SyncAccessContext $context, string $key, array $payload): Medicine
    {
        abort_unless(in_array('medicines.manage', $context->permissions, true), 403);
        Validator::make($payload, [
            'idempotency_key' => ['required', 'uuid', Rule::in([$key])],
            'actor_id' => ['required', 'string', Rule::in([(string) $context->userId])],
            'brand_name' => ['required', 'string', 'max:180'],
        ])->validate();
        // Only the actual catalog fields participate in the request hash.
        $catalog = array_intersect_key($payload, array_flip([
            'pharmacist_approved', 'medicine_code', 'brand_name', 'barcode', 'purchase_unit', 'sale_unit',
            'units_per_purchase_unit', 'reorder_level', 'prescription_required', 'batch_tracking_required',
            'expiry_tracking_required', 'is_active', 'generic_name', 'strength', 'dosage_form',
        ]));
        ksort($catalog);
        $hash = hash('sha256', json_encode($catalog, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $brandKey = hash('sha256', mb_strtolower(trim($payload['brand_name'])));

        return $context->tenant->run(fn () => DB::transaction(function () use ($context, $key, $catalog, $hash, $brandKey): Medicine {
            // Reserve the UUID and normalized brand atomically. No desktop source ID is used.
            DB::table('mobile_catalog_request_receipts')->insertOrIgnore([
                'idempotency_key' => $key, 'actor_id' => $context->userId, 'payload_hash' => $hash,
                'brand_key' => $brandKey, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $receipt = DB::table('mobile_catalog_request_receipts')->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($receipt === null) {
                throw ValidationException::withMessages(['brand_name' => 'A medicine request for this brand already exists.']);
            }
            abort_unless((int) $receipt->actor_id === $context->userId && hash_equals($receipt->payload_hash, $hash), 409, 'Catalog request identity conflict.');
            if ($receipt->medicine_id !== null) {
                return Medicine::query()->findOrFail($receipt->medicine_id);
            }
            $medicine = $this->create($catalog);
            DB::table('mobile_catalog_request_receipts')->where('idempotency_key', $key)->update(['medicine_id' => $medicine->id, 'updated_at' => now()]);

            return $medicine;
        }));
    }
}
