<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Branch;
use App\Models\DailyClosing;
use App\Models\JournalEntry;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\StockLocation;
use App\Models\User;
use App\Services\Access\RbacProvisioner;
use App\Services\DailyClosing\BusinessDateResolver;
use App\Services\DailyClosing\DailyClosingService;
use App\Services\Subscriptions\TrialProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DailyClosingTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_closing_user_cannot_view_or_mutate_another_branch(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@example.test', 'password123');
        [$main, $other] = $tenant->run(function () use ($owner): array {
            $make = function (string $code): StockLocation {
                $branch = Branch::query()->create(['code' => $code, 'name' => $code, 'is_active' => true]);

                return $branch->locations()->create(['code' => 'MAIN', 'name' => $code.' stock', 'kind' => 'store', 'is_active' => true]);
            };
            $main = $make('ASSIGNED');
            $other = $make('FORBIDDEN');
            $user = User::query()->findOrFail($owner->id);
            $user->forceFill(['branch_access_mode' => 'assigned'])->save();
            $user->branches()->sync([$main->branch_id]);

            return [$main, $other];
        });
        $this->onTenantDomain($tenant)->actingAs($owner);
        $this->get('/daily-closing?location='.$main->id)->assertOk()->assertDontSee('FORBIDDEN stock');
        $this->get('/daily-closing?location='.$other->id)->assertForbidden();
        $this->post('/daily-closing/shifts/open', ['stock_location_id' => $other->id, 'opening_cash' => 0])->assertForbidden();
        $this->post('/daily-closing/finalize', ['stock_location_id' => $other->id, 'counted_cash' => 0])->assertForbidden();
        $this->post('/daily-closing/finalize', ['stock_location_id' => $main->id, 'counted_cash' => 0])->assertRedirect()->assertSessionHasNoErrors();
        $closing = $tenant->run(fn () => DailyClosing::query()->where('stock_location_id', $main->id)->sole());
        $tenant->run(fn () => User::query()->findOrFail($owner->id)->branches()->sync([$other->branch_id]));
        $this->post('/daily-closing/'.$closing->id.'/approve')->assertForbidden();
        $this->post('/daily-closing/'.$closing->id.'/reopen', ['reason' => 'No access'])->assertForbidden();
    }

    public function test_finalized_daily_closing_is_audited_and_can_be_approved_and_reopened(): void
    {
        $tenant = $this->createTenant(['slug' => 'closing-test']);
        app(TrialProvisioner::class)->provision($tenant);

        $tenant->run(function () use ($tenant): void {
            $roles = app(RbacProvisioner::class)->ensureForTenant($tenant);
            $owner = User::query()->create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password', 'is_active' => true]);
            $owner->roles()->sync([$roles['owner']->id]);
            $branch = Branch::query()->create(['code' => 'KBL', 'name' => 'Kabul', 'is_default' => true, 'is_active' => true]);
            $location = StockLocation::query()->create(['branch_id' => $branch->id, 'code' => 'MAIN', 'name' => 'Main', 'is_default' => true, 'is_active' => true]);

            $sale = Sale::query()->create([
                'sale_number' => 'POS-TEST',
                'stock_location_id' => $location->id,
                'business_date' => app(BusinessDateResolver::class)->resolve($tenant),
                'status' => 'completed',
                'currency' => 'AFN',
                'subtotal' => 100,
                'discount_total' => 0,
                'tax_total' => 0,
                'grand_total' => 100,
                'paid_total' => 100,
                'due_total' => 0,
                'change_total' => 0,
                'payment_status' => 'paid',
                'created_by' => $owner->id,
                'completed_at' => now(),
            ]);

            SalePayment::query()->create([
                'sale_id' => $sale->id,
                'payment_number' => 'PAY-TEST',
                'method' => 'cash',
                'amount' => 100,
                'currency' => 'AFN',
                'paid_at' => now(),
                'created_by' => $owner->id,
            ]);
        });

        $host = $this->tenantHost($tenant);
        $this->onTenantDomain($tenant);

        $tenant->run(function () use ($host): void {
            $owner = User::query()->where('email', 'owner@example.test')->firstOrFail();
            $location = StockLocation::query()->where('code', 'MAIN')->firstOrFail();

            $this->actingAs($owner)->withHeader('Host', $host)->post('/daily-closing/finalize', [
                'stock_location_id' => $location->id,
                'counted_cash' => 95,
                'notes' => 'Cash shortage counted at close',
            ])->assertRedirect()->assertSessionHasNoErrors();

            $closing = DailyClosing::query()->firstOrFail();
            $this->assertSame('finalized', $closing->status);
            $this->assertSame('100.0000', $closing->cash_collected);
            $this->assertSame('100.0000', $closing->expected_cash);
            $this->assertSame('-5.0000', $closing->variance);
            $varianceEntry = JournalEntry::query()->where('source_type', DailyClosing::class)->where('source_id', $closing->id)->firstOrFail();
            $this->assertSame('5.0000', $varianceEntry->total_debit);
            $this->assertSame('5.0000', $varianceEntry->total_credit);
            $this->assertSame(1, $closing->events()->where('event_type', 'finalized')->count());
            $this->assertTrue(app(DailyClosingService::class)->salesBlocked($location, $closing->business_date->toDateString()));

            $this->actingAs($owner)->withHeader('Host', $host)->post('/daily-closing/'.$closing->id.'/approve')->assertRedirect();
            $this->assertSame('approved', $closing->fresh()->status);

            $this->actingAs($owner)->withHeader('Host', $host)->post('/daily-closing/'.$closing->id.'/reopen', ['reason' => 'Correction required'])->assertRedirect();
            $this->assertSame('reopened', $closing->fresh()->status);
            $this->assertFalse(app(DailyClosingService::class)->salesBlocked($location, $closing->business_date->toDateString()));
            $this->assertSame(3, $closing->events()->count());
            $this->assertSame('reversed', $varianceEntry->fresh()->status);
            $this->assertSame(1, JournalEntry::query()->where('reversal_of_id', $varianceEntry->id)->count());
        });
    }
}
