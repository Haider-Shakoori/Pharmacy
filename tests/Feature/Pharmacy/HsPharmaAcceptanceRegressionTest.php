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
