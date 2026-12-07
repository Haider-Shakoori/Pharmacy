<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\Sale;
use App\Models\User;
use App\Services\Access\RbacProvisioner;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Subscriptions\TrialProvisioner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebPrescriptionReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_web_rx_checkout_requires_pharmacist_and_records_review_without_posting_invalid_sales(): void
    {
        $tenant = $this->createTenant(['slug' => 'rx-review']);
        app(TrialProvisioner::class)->provision($tenant);
        $location = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        [$cashier, $pharmacist, $medicine] = app(TenantContext::class)->run($tenant, function () use ($tenant, $location) {
            $roles = app(RbacProvisioner::class)->ensureForTenant($tenant);
            $cashier = User::query()->create(['name' => 'Cashier', 'email' => 'cashier@rx.test', 'password' => 'password', 'is_active' => true]);
            $cashier->roles()->sync([$roles['cashier']->id]);
            $pharmacist = User::query()->create(['name' => 'Pharmacist', 'email' => 'pharmacist@rx.test', 'password' => 'password', 'is_active' => true]);
            $pharmacist->roles()->sync([$roles['pharmacist']->id]);
            $medicine = Medicine::query()->create(['medicine_code' => 'RX-1', 'brand_name' => 'Prescription medicine', 'prescription_required' => true]);
            ProductBatch::query()->create([
                'medicine_id' => $medicine->id, 'branch_id' => $location->branch_id,
                'stock_location_id' => $location->id, 'batch_key' => 'RX-LOT',
                'status' => 'active', 'received_quantity' => '10', 'available_quantity' => '10',
                'purchase_cost' => '10', 'sale_price' => '20', 'expires_at' => today()->addYear(),
            ]);

            return [$cashier, $pharmacist, $medicine];
        });

        $payload = [
            'stock_location_id' => $location->id, 'idempotency_key' => 'rx-sale-1',
            'lines' => [['medicine_id' => $medicine->id, 'quantity' => '2']],
            'payments' => [['method' => 'cash', 'amount' => '40']],
        ];
        $review = ['prescription_reference' => 'RX123', 'prescriber_name' => 'Test doctor', 'prescription_date' => today()->toDateString(), 'prescription_reviewed' => true];
        $this->actingAs($cashier);
        $this->onTenantDomain($tenant)->postJson('/pos/sales', [...$payload, ...$review])->assertUnprocessable()->assertJsonValidationErrors('prescription_reviewed');

        $this->actingAs($pharmacist);
        $this->onTenantDomain($tenant)->postJson('/pos/sales', $payload)->assertUnprocessable()->assertJsonValidationErrors(['prescription_reference', 'prescriber_name', 'prescription_date', 'prescription_reviewed']);
        $this->onTenantDomain($tenant)->postJson('/pos/sales', [...$payload, ...$review, 'prescription_date' => today()->addDay()->toDateString()])->assertUnprocessable()->assertJsonValidationErrors('prescription_date');
        $this->onTenantDomain($tenant)->postJson('/pos/sales', [...$payload, ...$review, 'prescription_reviewed' => false])->assertUnprocessable()->assertJsonValidationErrors('prescription_reviewed');
        app(TenantContext::class)->run($tenant, function (): void {
            $this->assertSame(0, Sale::query()->count());
            $this->assertSame('10.0000', ProductBatch::query()->firstOrFail()->available_quantity);
        });

        $id = (string) Str::uuid();
        $draft = ['id' => $id, 'version' => 0, 'stock_location_id' => $location->id, 'lines' => $payload['lines'], 'estimated_total' => 40];
        $this->onTenantDomain($tenant)->postJson('/pos/held', $draft)->assertOk();
        $this->onTenantDomain($tenant)->getJson('/pos/held/'.$id)->assertOk()->assertJsonPath('cart.0.prescription_required', true);
        $heldCheckout = [...$payload, 'idempotency_key' => 'held:'.$id, 'held_version' => 1];
        $this->onTenantDomain($tenant)->postJson('/pos/held/'.$id.'/checkout', $heldCheckout)->assertUnprocessable()->assertJsonValidationErrors('prescription_reviewed');
        $saleId = $this->onTenantDomain($tenant)->postJson('/pos/held/'.$id.'/checkout', [...$heldCheckout, ...$review])->assertCreated()->json('sale_id');
        $this->onTenantDomain($tenant)->postJson('/pos/held/'.$id.'/checkout', [...$heldCheckout, ...$review])->assertCreated()->assertJsonPath('sale_id', $saleId);
        app(TenantContext::class)->run($tenant, function () use ($saleId, $pharmacist): void {
            $sale = Sale::query()->findOrFail($saleId);
            $this->assertSame((string) $pharmacist->id, (string) $sale->prescription_reviewed_by);
            $this->assertNotNull($sale->prescription_reviewed_at);
            $this->assertSame(1, Sale::query()->count());
            $this->assertSame('8.0000', ProductBatch::query()->firstOrFail()->available_quantity);
        });
    }
}
