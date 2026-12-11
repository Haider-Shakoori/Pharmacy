<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Medicine;
use App\Services\Access\RbacProvisioner;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Subscriptions\TrialProvisioner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

class HsPharmaAcceptanceRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorized_user_can_render_create_form_save_medicine_and_render_edit_form(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@medicine-render.test', 'password123');
        $this->onTenantDomain($tenant)->actingAs($owner, 'web');

        $this->get('/medicines/create')->assertOk()
            ->assertSee('name="brand_name"', false)
            ->assertSee('name="medicine_code"', false)
            ->assertSee('Create medicine');

        $this->post('/medicines', [
            'medicine_code' => 'QA-RENDER-01',
            'brand_name' => 'QA medicine fixture',
            'purchase_unit' => 'pack',
            'sale_unit' => 'unit',
            'units_per_purchase_unit' => 1,
            'reorder_level' => 0,
            'prescription_required' => false,
            'batch_tracking_required' => true,
            'expiry_tracking_required' => true,
            'is_active' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $medicine = app(TenantContext::class)->run($tenant, fn () => Medicine::query()->where('medicine_code', 'QA-RENDER-01')->sole());
        $this->get('/medicines/'.$medicine->id.'/edit')->assertOk()
            ->assertSee('QA medicine fixture')
            ->assertSee('Save medicine')
            ->assertSee('name="_method" value="PUT"', false);
    }

    public function test_authorized_user_can_persist_medicine_edit_and_cannot_duplicate_another_medicine(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@medicine-update.test', 'password123');

        [$medicine, $other] = app(TenantContext::class)->run($tenant, fn () => [
            Medicine::query()->create(['medicine_code' => 'QA-EDIT-01', 'barcode' => 'QA-BAR-01', 'brand_name' => 'Before edit']),
            Medicine::query()->create(['medicine_code' => 'QA-EDIT-02', 'barcode' => 'QA-BAR-02', 'brand_name' => 'Other medicine']),
        ]);

        $this->onTenantDomain($tenant)->actingAs($owner, 'web');
        $url = '/medicines/'.$medicine->id;
        $payload = [
            'medicine_code' => $medicine->medicine_code,
            'barcode' => $medicine->barcode,
            'brand_name' => 'After edit',
            'purchase_unit' => 'pack',
            'sale_unit' => 'unit',
            'units_per_purchase_unit' => 2,
            'reorder_level' => 3,
            'prescription_required' => false,
            'batch_tracking_required' => true,
            'expiry_tracking_required' => true,
            'is_active' => true,
            'notes' => 'QA updated notes',
        ];

        $this->from($url.'/edit')->put($url, $payload)
            ->assertRedirect()->assertSessionHasNoErrors();
        app(TenantContext::class)->run($tenant, function () use ($medicine): void {
            $updated = Medicine::query()->findOrFail($medicine->id);
            $this->assertSame('After edit', $updated->brand_name);
            $this->assertSame('QA updated notes', $updated->notes);
            $this->assertSame('2.0000', $updated->units_per_purchase_unit);
            $this->assertSame('3.0000', $updated->reorder_level);
            $this->assertSame('QA-EDIT-01', $updated->medicine_code);
            $this->assertSame('QA-BAR-01', $updated->barcode);
        });

        $this->from($url.'/edit')->put($url, array_replace($payload, [
            'medicine_code' => $other->medicine_code,
            'barcode' => $other->barcode,
            'brand_name' => 'Must not persist',
        ]))->assertRedirect()->assertSessionHasErrors(['medicine_code', 'barcode']);

        app(TenantContext::class)->run($tenant, function () use ($medicine, $other): void {
            $this->assertSame('After edit', Medicine::query()->findOrFail($medicine->id)->brand_name);
            $this->assertSame('Other medicine', Medicine::query()->findOrFail($other->id)->brand_name);
            $this->assertSame(2, Medicine::query()->count());
        });
    }

    public function test_sidebar_navigation_labels_render_in_each_supported_locale(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@nav-render.test', 'password123');
        $this->onTenantDomain($tenant)->actingAs($owner, 'web');

        $keys = ['pos_invoices', 'purchasing', 'supplier_list', 'daily_closing', 'roles_permissions'];
        foreach (['en', 'fa', 'ps'] as $locale) {
            $response = $this->withSession(['locale' => $locale])->get('/')->assertOk();
            foreach ($keys as $key) {
                $fullKey = 'pharmacy.nav.'.$key;
                $this->assertTrue(Lang::hasForLocale($fullKey, $locale), $locale.': '.$fullKey);
                $response->assertSee(Lang::get($fullKey, [], $locale))
                    ->assertDontSee($fullKey);
            }
        }
    }
}
