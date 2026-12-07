<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\Sale;
use App\Services\Access\RbacProvisioner;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Sales\PosSaleService;
use App\Services\Settings\PharmacySettings;
use App\Services\Subscriptions\TrialProvisioner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ClientPriorityPosTest extends TestCase
{
    use RefreshDatabase;

    public function test_walk_in_override_is_disabled_by_default_and_has_no_percentage_ceiling_when_enabled(): void
    {
        $tenant = $this->createTenant(['slug' => 'walk-in-hotfix']);
        $location = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@walk-in.test', 'password123');
        app(TenantContext::class)->run($tenant, function () use ($tenant, $location, $owner): void {
            $settings = app(PharmacySettings::class);
            $this->assertFalse($settings->sales($tenant)['allow_walk_in_total_override']);
            $lines = [];
            foreach ([240, 144, 96] as $index => $price) {
                $medicine = Medicine::query()->create(['medicine_code' => 'MED-'.$index, 'brand_name' => 'Medicine '.$index]);
                ProductBatch::query()->create([
                    'medicine_id' => $medicine->id, 'branch_id' => $location->branch_id,
                    'stock_location_id' => $location->id, 'batch_key' => 'LOT-'.$index,
                    'status' => 'active', 'received_quantity' => '10', 'available_quantity' => '10',
                    'purchase_cost' => '20', 'sale_price' => $price,
                    'expires_at' => today()->addYear(),
                ]);
                $lines[] = ['medicine_id' => $medicine->id, 'quantity' => '1'];
            }
            $data = [
                'stock_location_id' => $location->id, 'idempotency_key' => 'adjusted-walk-in',
                'lines' => $lines, 'walk_in_total' => '600',
                'payments' => [['method' => 'cash', 'amount' => '600']],
            ];
            $service = app(PosSaleService::class);
            try {
                $service->checkout($owner, $data);
                $this->fail('Adjustment must be disabled by default.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('walk_in_total', $exception->errors());
                $this->assertSame(0, Sale::query()->count());
            }
            $settings->record($tenant)->update(['sales_policy' => [
                ...$settings->sales($tenant), 'allow_walk_in_total_override' => true,
            ]]);
            // A new checkout request resolves a fresh settings service.
            $service = app(PosSaleService::class);
            $this->assertTrue(app(PharmacySettings::class)->sales($tenant)['allow_walk_in_total_override']);
            $this->assertTrue($owner->hasPermission('pos.price_override'));
            $sale = $service->checkout($owner, $data);
            $this->assertSame('600.0000', $sale->grand_total);
            $this->assertStringContainsString('Walk-in total adjustment:', $sale->notes);
            $this->assertStringNotContainsString('reason:', $sale->notes);
            $this->assertSame(['300.0000', '180.0000', '120.0000'], $sale->lines->sortByDesc('line_total')->pluck('line_total')->values()->all());
            $this->assertSame(['240.0000', '144.0000', '96.0000'], ProductBatch::query()->orderByDesc('sale_price')->pluck('sale_price')->all());
            $this->assertSame($sale->id, $service->checkout($owner, $data)->id);
        });
    }

    public function test_empty_pos_search_only_lists_available_stock_when_setting_enabled(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant(['slug' => 'browse-hotfix']);
        app(TrialProvisioner::class)->provision($tenant);
        $location = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@browse.test', 'password123');
        app(TenantContext::class)->run($tenant, function () use ($location): void {
            foreach (['active', 'expired', 'empty'] as $status) {
                $medicine = Medicine::query()->create(['medicine_code' => $status, 'brand_name' => $status === 'active' ? 'Panadol' : $status, 'strength' => '500 mg', 'generic_name' => $status === 'active' ? 'Paracetamol' : null, 'barcode' => $status === 'active' ? '1234567890123' : null]);
                ProductBatch::query()->create([
                    'medicine_id' => $medicine->id, 'branch_id' => $location->branch_id,
                    'stock_location_id' => $location->id, 'batch_key' => $status,
                    'status' => 'active', 'received_quantity' => '10',
                    'available_quantity' => $status === 'empty' ? '0' : '10',
                    'expires_at' => $status === 'expired' ? today()->subDay() : today()->addYear(),
                    'purchase_cost' => '10', 'sale_price' => '20',
                ]);
            }
        });
        $this->actingAs($owner);
        $this->onTenantDomain($tenant)->get('/pos')->assertOk()->assertViewIs('pharmacy.pos.index')->assertViewHas('showAvailableMedicines', false);
        $this->onTenantDomain($tenant)->getJson('/pos/search?location='.$location->id)->assertOk()->assertJsonCount(0, 'data');
        app(TenantContext::class)->run($tenant, function () use ($tenant): void {
            $settings = app(PharmacySettings::class);
            $settings->record($tenant)->update(['sales_policy' => [
                ...$settings->sales($tenant), 'show_available_medicines' => true,
            ]]);
        });
        $this->onTenantDomain($tenant)->get('/pos')->assertOk()->assertViewIs('pharmacy.pos.grid')->assertViewHas('showAvailableMedicines', true);
        $this->onTenantDomain($tenant)->getJson('/pos/search?location='.$location->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'active');

        foreach (['panadol', 'PANADOL 500 mg', 'paracetamol', 'ACTIVE', '1234567890123'] as $term) {
            $this->onTenantDomain($tenant)->getJson('/pos/search?'.http_build_query(['location' => $location->id, 'q' => $term]))
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'active');
        }
        foreach (['not-found', 'expired', 'empty'] as $term) {
            $this->onTenantDomain($tenant)->getJson('/pos/search?'.http_build_query(['location' => $location->id, 'q' => $term]))
                ->assertOk()->assertJsonCount(0, 'data');
        }

        app(TenantContext::class)->run($tenant, function () use ($tenant): void {
            $settings = app(PharmacySettings::class);
            $settings->record($tenant)->update(['sales_policy' => [
                ...$settings->sales($tenant), 'show_available_medicines' => false,
            ]]);
        });
        $this->onTenantDomain($tenant)->get('/pos')->assertOk()->assertViewIs('pharmacy.pos.index')->assertViewHas('showAvailableMedicines', false);
        $this->onTenantDomain($tenant)->getJson('/pos/search?location='.$location->id)->assertOk()->assertJsonCount(0, 'data');
    }
}
