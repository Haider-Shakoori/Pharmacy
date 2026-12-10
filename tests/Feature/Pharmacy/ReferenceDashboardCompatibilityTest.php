<?php

namespace Tests\Feature\Pharmacy;

use App\Services\Access\RbacProvisioner;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Subscriptions\TrialProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReferenceDashboardCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_reference_dashboard_is_opt_in_and_uses_existing_data_contract(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@reference.test', 'password123');
        $this->onTenantDomain($tenant)->actingAs($owner, 'web');

        config(['pharmacy.reference_dashboard_enabled' => false]);
        $this->get('/')->assertOk()->assertDontSee('data-dashboard-version="screenshot-20261023-v2"', false);

        config(['pharmacy.reference_dashboard_enabled' => true]);
        $this->get('/')->assertOk()->assertSee('data-dashboard-version="screenshot-20261023-v2"', false)
            ->assertViewHas('chartSeries')->assertViewHas('subscriptionHealth');
    }
}
