<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Medicine;
use App\Services\Access\RbacProvisioner;
use App\Services\Subscriptions\TrialProvisioner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LabelPrintingCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_labels_preserve_presets_and_reject_invalid_layout(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@labels.test', 'password123');
        $medicine = app(TenantContext::class)->run($tenant, fn () => Medicine::query()->create([
            'medicine_code' => 'LBL-TEST', 'brand_name' => 'Label fixture',
        ]));
        $this->onTenantDomain($tenant)->actingAs($owner, 'web');
        $this->get('/labels')->assertOk()->assertViewHas('designs', fn ($designs) => isset($designs['standard_compact'], $designs['barcode_price'], $designs['detailed_medicine'], $designs['text_only']));
        $this->get('/labels/designer')->assertOk();
        $this->get('/labels/print?'.http_build_query(['ids' => $medicine->id, 'design' => 'standard_compact']))
            ->assertOk()->assertSee('Label fixture')->assertSee($tenant->name);
        $this->postJson('/labels/designs', ['name' => 'Invalid layout', 'layout' => json_encode(['size' => ['w' => 999, 'h' => 40], 'fields' => [], 'visible' => []])])
            ->assertUnprocessable()->assertJsonValidationErrors('size.w');
    }
}
