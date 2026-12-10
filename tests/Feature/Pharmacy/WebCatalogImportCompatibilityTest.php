<?php

namespace Tests\Feature\Pharmacy;

use App\Models\User;
use App\Services\Access\RbacProvisioner;
use App\Services\Subscriptions\TrialProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebCatalogImportCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_template_is_restored_without_widening_branch_access(): void
    {
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@example.test', 'password123');

        $this->onTenantDomain($tenant)->actingAs($owner)
            ->get('/medicines/import-template')->assertOk()
            ->assertDownload('medicine-import-template.csv');

        $tenant->run(fn () => User::query()->whereKey($owner->id)->update(['branch_access_mode' => 'assigned']));

        $this->onTenantDomain($tenant)->actingAs($owner)
            ->get('/medicines/import-template')->assertForbidden();
        $this->onTenantDomain($tenant)->actingAs($owner)
            ->post('/medicines/import')->assertForbidden();
    }
}
