<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Medicine;
use App\Services\Mobile\MobileAccessService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MobileMedicineCreateController extends Controller
{
    public function __invoke(Request $request, MobileAccessService $access): JsonResponse
    {
        return $access->mutate($request, function ($context) use ($request): JsonResponse {
            abort_unless(in_array('medicines.manage', $context->permissions, true), 403);

            $operation = function () use ($request): JsonResponse {
                $data = Validator::make($request->all(), [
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

                return response()->json(['data' => ['id' => $medicine->id]], 201);
            };

            return tenancy()->initialized && (string) tenancy()->tenant->id === (string) $context->tenant->id
                ? $operation()
                : $context->tenant->run($operation);
        });
    }
}
