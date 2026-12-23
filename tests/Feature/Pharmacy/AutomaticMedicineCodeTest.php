<?php

namespace Tests\Feature\Pharmacy;

use App\Http\Requests\Pharmacy\StoreMedicineRequest;
use App\Models\Medicine;
use App\Services\Mobile\MobileMedicineCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class AutomaticMedicineCodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_creation_without_code_allocates_unique_codes_and_preserves_legacy_identity(): void
    {
        $tenant = $this->createTenant();
        $tenant->run(function (): void {
            $first = Medicine::query()->create(['brand_name' => 'QA Generated A']);
            $second = Medicine::query()->create(['brand_name' => 'QA Generated B', 'medicine_code' => null]);
            $legacy = Medicine::query()->create(['brand_name' => 'QA Legacy', 'medicine_code' => 'LEGACY-001', 'barcode' => 'QA-BARCODE']);

            $this->assertMatchesRegularExpression('/^MED-[0-9A-HJKMNP-TV-Z]{26}$/', $first->medicine_code);
            $this->assertMatchesRegularExpression('/^MED-[0-9A-HJKMNP-TV-Z]{26}$/', $second->medicine_code);
            $this->assertNotSame($first->medicine_code, $second->medicine_code);
            $this->assertSame('LEGACY-001', $legacy->fresh()->medicine_code);
            $this->assertSame('QA-BARCODE', $legacy->fresh()->barcode);

            $code = $first->medicine_code;
            $first->update(['brand_name' => 'QA Renamed']);
            $this->assertSame($code, $first->fresh()->medicine_code);
        });
    }

    public function test_manual_creation_validation_no_longer_requires_a_code(): void
    {
        $tenant = $this->createTenant();
        $tenant->run(function (): void {
            $data = [
                'brand_name' => 'QA Manual',
                'purchase_unit' => 'pack',
                'sale_unit' => 'unit',
                'units_per_purchase_unit' => 1,
                'reorder_level' => 0,
                'prescription_required' => false,
                'batch_tracking_required' => true,
                'expiry_tracking_required' => true,
                'is_active' => true,
            ];
            $validated = Validator::make($data, (new StoreMedicineRequest)->rules())->validate();
            $medicine = Medicine::query()->create($validated);

            $this->assertStringStartsWith('MED-', $medicine->fresh()->medicine_code);

            $mobile = app(MobileMedicineCatalogService::class)->create(array_replace($data, [
                'brand_name' => 'QA Mobile',
                'pharmacist_approved' => true,
            ]));
            $this->assertStringStartsWith('MED-', $mobile->fresh()->medicine_code);
            $this->assertNotSame($medicine->medicine_code, $mobile->medicine_code);
        });
    }
}
