<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Branch;
use App\Models\JournalEntry;
use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Inventory\ImportMedicineCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CombinedMedicineStockImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_simple_csv_creates_catalog_and_opening_stock_with_balanced_journal_then_rejects_duplicate(): void
    {
        $tenant = $this->createTenant();
        $tenant->run(function (): void {
            $user = User::factory()->create(['is_active' => true]);
            $location = $this->location();
            $csv = "brand_name,strength,quantity,purchase_cost,sale_price,expires_at,batch_number\nQA Stock,10 mg,5,2,3,2035-12-31,LOT-QA\nQA Catalog,20 mg,,,,,\n";
            $result = $this->import($csv, $location, $user->id);
            $this->assertSame(['created' => 2, 'skipped' => 0, 'stock_created' => 1], $result);
            $medicine = Medicine::query()->where('brand_name', 'QA Stock')->sole();
            $this->assertStringStartsWith('CSV-', $medicine->medicine_code);
            $batch = ProductBatch::query()->sole();
            $this->assertSame($medicine->id, $batch->medicine_id);
            $this->assertSame($location->id, $batch->stock_location_id);
            $this->assertSame('LOT-QA', $batch->batch_number);
            $this->assertSame('2035-12-31', $batch->expires_at->format('Y-m-d'));
            $this->assertSame('5.0000', $batch->available_quantity);
            $this->assertSame('2.0000', $batch->purchase_cost);
            $this->assertSame('3.0000', $batch->sale_price);
            $this->assertSame('opening_balance', StockMovement::query()->sole()->movement_type);
            $journal = JournalEntry::query()->where('source_event', 'opening_stock')->sole();
            $this->assertSame('10.0000', $journal->total_debit);
            $this->assertSame('10.0000', $journal->total_credit);
            $this->assertSame(2, $journal->lines()->count());
            try {
                $this->import($csv, $location, $user->id);
                $this->fail('Duplicate opening stock was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('csv', $exception->errors());
            }
            $this->assertSame(2, Medicine::query()->count());
            $this->assertSame(1, ProductBatch::query()->count());
            $this->assertSame(1, StockMovement::query()->count());
            $this->assertSame(1, JournalEntry::query()->count());
            $this->assertSame('5.0000', $batch->fresh()->available_quantity);
        });
    }

    public function test_stock_without_location_confirmation_and_invalid_stock_roll_back_all_rows(): void
    {
        $tenant = $this->createTenant();
        $tenant->run(function (): void {
            $user = User::factory()->create(['is_active' => true]);
            $location = $this->location();
            $csv = "brand_name,strength,quantity,purchase_cost,sale_price,expires_at,batch_number\nQA Good,10 mg,5,2,3,2035-12-31,LOT-A\nQA Bad,20 mg,2,1,3,,LOT-B\n";
            foreach ([[null, null], [$location, $user->id]] as [$target, $actor]) {
                try {
                    $this->import($csv, $target, $actor);
                    $this->fail('Invalid stock was accepted.');
                } catch (ValidationException $exception) {
                    $this->assertArrayHasKey('csv', $exception->errors());
                }
                $this->assertSame(0, Medicine::query()->count());
                $this->assertSame(0, ProductBatch::query()->count());
                $this->assertSame(0, StockMovement::query()->count());
                $this->assertSame(0, JournalEntry::query()->count());
            }
        });
    }

    public function test_catalog_only_remains_compatible_and_simple_import_matches_an_existing_medicine(): void
    {
        $tenant = $this->createTenant();
        $tenant->run(function (): void {
            $this->assertSame(['created' => 1, 'skipped' => 0], $this->import("brand_name,generic_name,strength,dosage_form,medicine_code\nQA Existing,Generic,10 mg,Tablet,OLD-QA\n"));
            $user = User::factory()->create(['is_active' => true]);
            $location = $this->location();
            $this->assertSame(['created' => 0, 'skipped' => 1, 'stock_created' => 1], $this->import("brand_name,strength,quantity,purchase_cost,sale_price,expires_at,batch_number\nQA Existing,10 mg,2,1,3,2035-12-31,LOT-QA\n", $location, $user->id));
            $this->assertSame(1, Medicine::query()->count());
            $this->assertSame('OLD-QA', Medicine::query()->sole()->medicine_code);
            $this->assertSame('2.0000', ProductBatch::query()->sole()->available_quantity);
        });
    }

    private function location(): StockLocation
    {
        $branch = Branch::query()->create(['code' => 'QA', 'name' => 'QA', 'is_active' => true, 'is_default' => true]);

        return StockLocation::query()->create(['branch_id' => $branch->id, 'code' => 'QA', 'name' => 'QA', 'kind' => 'store', 'is_active' => true, 'is_default' => true]);
    }

    private function import(string $csv, ?StockLocation $location = null, ?int $actor = null): array
    {
        $file = tempnam(sys_get_temp_dir(), 'qa-medicine-csv-');
        file_put_contents($file, $csv);
        try {
            return app(ImportMedicineCatalog::class)->import($file, $location, $actor);
        } finally {
            unlink($file);
        }
    }
}
