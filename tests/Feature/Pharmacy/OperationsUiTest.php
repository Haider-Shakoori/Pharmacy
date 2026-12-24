<?php

namespace Tests\Feature\Pharmacy;

use App\Services\Access\RbacProvisioner;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Settings\PharmacySettings;
use App\Services\Subscriptions\TrialProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperationsUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_render_all_redesigned_workspaces(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@operations-ui.test', 'password123');
        $settings = app(PharmacySettings::class);
        $settings->persist($tenant, $settings->profile($tenant), $settings->dailyClosing($tenant), null, ['show_available_medicines' => true]);

        $this->onTenantDomain($tenant)->actingAs($owner, 'web');

        foreach ([
            '/accounting/expenses',
            '/pos',
            '/pos/invoices',
            '/medicines',
            '/inventory',
            '/labels',
            '/purchase-orders',
            '/customers',
            '/suppliers',
            '/safe',
            '/accounting',
            '/daily-closing',
        ] as $path) {
            $this->get($path)->assertOk()->assertSee('pharmacy-operations-ui.css', false);
        }

        $this->get('/inventory')->assertOk()
            ->assertSee('id="stock-csv-template"', false)
            ->assertSee('id="stock-csv-upload"', false)
            ->assertSee('id="opening-stock-csv-upload"', false);
        $this->get('/labels')->assertOk()->assertSee('name="design"', false)
            ->assertSee('name="ids"', false);
        $this->get('/accounting/expenses')->assertOk()->assertSee('name="idempotency_key"', false);
    }
}
