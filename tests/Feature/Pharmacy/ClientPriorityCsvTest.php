<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Inventory\ImportInventoryStock;
use App\Services\Inventory\ImportMedicineCatalog;
use App\Services\Inventory\InventoryProvisioner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ClientPriorityCsvTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_import_preserves_unicode_and_is_idempotent(): void
    {
        $tenant = $this->createTenant(['slug' => 'catalog-csv-test']);
        app(TenantContext::class)->run($tenant, function (): void {
            $path = $this->csv(['brand_name', 'strength'], [['پاراستامول', '500 mg'], ['درمل', '250 mg']]);
            try {
                $service = app(ImportMedicineCatalog::class);
                $this->assertSame(['created' => 2, 'skipped' => 0], $service->import($path));
                $this->assertSame(['created' => 0, 'skipped' => 2], $service->import($path));
                $this->assertDatabaseHas('medicines', ['brand_name' => 'پاراستامول', 'strength' => '500 mg']);
                $this->assertDatabaseCount('medicines', 2);
            } finally {
                unlink($path);
            }
        });
    }

    public function test_catalog_conflict_rolls_back_entire_file(): void
    {
        $tenant = $this->createTenant(['slug' => 'catalog-conflict-test']);
        app(TenantContext::class)->run($tenant, function (): void {
            Medicine::query()->create(['medicine_code' => 'EXISTING', 'brand_name' => 'Original']);
            $path = $this->csv(['brand_name', 'medicine_code'], [['New medicine', 'NEW'], ['Conflicting medicine', 'EXISTING']]);
            try {
                try {
                    app(ImportMedicineCatalog::class)->import($path);
                    $this->fail('Conflicting code must reject the import.');
                } catch (ValidationException) {
                    $this->assertDatabaseCount('medicines', 1);
                    $this->assertDatabaseHas('medicines', ['medicine_code' => 'EXISTING', 'brand_name' => 'Original']);
                }
            } finally {
                unlink($path);
            }
        });
    }

    public function test_inventory_import_adds_stock_once_and_skips_blank_rows(): void
    {
        $tenant = $this->createTenant(['slug' => 'stock-csv-test']);
        $location = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        app(TenantContext::class)->run($tenant, function () use ($location): void {
            $user = User::query()->create(['name' => 'Owner', 'email' => 'stock@example.test', 'password' => 'password123']);
            $medicine = Medicine::query()->create(['medicine_code' => 'MED-CSV', 'brand_name' => 'Medicine']);
            $blank = Medicine::query()->create(['medicine_code' => 'BLANK', 'brand_name' => 'Blank']);
            $service = app(ImportInventoryStock::class);
            $token = $service->token($location);
            $path = $this->csv(ImportInventoryStock::HEADERS, [
                [$medicine->id, $medicine->medicine_code, $medicine->brand_name, '', '', '10', '15', today()->addYear()->toDateString(), '5', $token],
                [$blank->id, $blank->medicine_code, $blank->brand_name, '', '', '', '', '', '', $token],
            ]);
            try {
                $this->assertSame(['created' => 1, 'skipped' => 0], $service->import($path, $location, $user->id));
                $this->assertSame(['created' => 0, 'skipped' => 1], $service->import($path, $location, $user->id));
                $batch = ProductBatch::query()->firstOrFail();
                $this->assertSame('5.0000', $batch->available_quantity);
                $this->assertSame('10.0000', $batch->purchase_cost);
                $this->assertNull($batch->batch_number);
                $this->assertSame(1, StockMovement::query()->count());
                $this->assertDatabaseCount('journal_entries', 1);
            } finally {
                unlink($path);
            }
        });
    }

    private function csv(array $header, array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'darmaltoon-csv-');
        $stream = fopen($path, 'wb');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $header, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($stream, $row, ',', '"', '');
        }
        fclose($stream);

        return $path;
    }
}
