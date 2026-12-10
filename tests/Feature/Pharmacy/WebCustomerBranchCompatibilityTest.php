<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\User;
use App\Services\Access\RbacProvisioner;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Subscriptions\TrialProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebCustomerBranchCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_customer_financials_and_receipts_are_location_scoped(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant();
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        app(TrialProvisioner::class)->provision($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@example.test', 'password123');
        [$customer, $local, $foreign, $other] = $tenant->run(function () use ($owner, $main): array {
            $branch = Branch::query()->create(['code' => 'B2', 'name' => 'Other', 'is_active' => true]);
            $other = $branch->locations()->create(['code' => 'MAIN', 'name' => 'Other stock', 'kind' => 'store', 'is_active' => true]);
            $customer = Customer::query()->create(['name' => 'Shared Customer', 'is_active' => true]);
            $make = fn ($location, $number, $total) => Sale::query()->create([
                'customer_id' => $customer->id, 'sale_number' => $number, 'stock_location_id' => $location->id,
                'business_date' => today(), 'status' => 'completed', 'currency' => 'AFN',
                'subtotal' => $total, 'discount_total' => 0, 'tax_total' => 0, 'grand_total' => $total,
                'paid_total' => 0, 'due_total' => $total, 'change_total' => 0, 'payment_status' => 'credit',
                'created_by' => $owner->id, 'completed_at' => now(),
            ]);
            $user = User::query()->findOrFail($owner->id);
            $user->forceFill(['branch_access_mode' => 'assigned'])->save();
            $user->branches()->sync([$main->branch_id]);

            return [$customer, $make($main, 'LOCAL-SALE', 100), $make($other, 'OTHER-SALE', 700), $other];
        });
        $url = '/customers/'.$customer->id;
        $this->onTenantDomain($tenant)->actingAs($owner);
        $this->get('/customers')->assertOk()->assertSee('100.00')->assertDontSee('700.00');
        $this->get($url)->assertOk()->assertSee('LOCAL-SALE')->assertDontSee('OTHER-SALE');
        $this->get($url.'/statement')->assertOk();
        $bulk = ['amount' => 101, 'currency' => 'AFN', 'method' => 'cash', 'idempotency_key' => (string) Str::uuid(), 'print' => 1];
        $this->post($url.'/bulk-payment', $bulk)->assertSessionHasErrors('amount');
        $data = ['sale_id' => $foreign->id, 'amount' => 10, 'method' => 'cash', 'idempotency_key' => (string) Str::uuid(), 'print' => 1];
        $this->post($url.'/payments', $data)->assertForbidden();
        $response = $this->post($url.'/payments', [...$data, 'sale_id' => $local->id])->assertRedirect()->assertSessionHasNoErrors();
        $receipt = $response->headers->get('Location');
        $this->get($receipt)->assertOk();
        $bulk['amount'] = 20;
        $combined = $this->post($url.'/bulk-payment', $bulk)->assertRedirect()->assertSessionHasNoErrors()->headers->get('Location');
        $this->get($combined)->assertOk();
        $this->post($url.'/bulk-payment', $bulk)->assertRedirect();
        $this->post($url.'/bulk-payment', [...$bulk, 'amount' => 21])->assertConflict();
        $tenant->run(fn () => User::query()->findOrFail($owner->id)->branches()->sync([$other->branch_id]));
        $this->get($receipt)->assertForbidden();
        $this->post(str_replace('/receipt', '/reverse', parse_url($receipt, PHP_URL_PATH)), ['reason' => 'No access'])->assertForbidden();
        $this->get($combined)->assertNotFound();
        $this->post($url.'/bulk-payment', $bulk)->assertConflict();
        $tenant->run(function () use ($local, $foreign): void {
            $this->assertSame('70.0000', $local->fresh()->due_total);
            $this->assertSame('700.0000', $foreign->fresh()->due_total);
        });
    }
}
