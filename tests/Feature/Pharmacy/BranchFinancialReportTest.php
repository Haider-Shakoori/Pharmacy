<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Branch;
use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\User;
use App\Services\Access\RbacProvisioner;
use App\Services\Accounting\AccountingProvisioner;
use App\Services\Accounting\AccountingReportService;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Branches\BranchFinancialReport;
use App\Services\Branches\BranchTransferService;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Subscriptions\TrialProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BranchFinancialReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_branch_finances_reversals_and_transit_are_reconciled_and_authorized(): void
    {
        $this->withoutVite();
        $this->freezeTime();
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@example.test', 'password123');
        [$other, $reader] = $tenant->run(function () use ($tenant, $main, $owner): array {
            $other = Branch::query()->create(['code' => 'B2', 'name' => 'Hidden Branch', 'is_active' => true]);
            $destination = $other->locations()->create(['code' => 'MAIN', 'name' => 'Stock B', 'kind' => 'store', 'is_active' => true]);
            $roles = app(RbacProvisioner::class)->ensureForTenant($tenant);
            $reader = User::query()->create(['name' => 'Branch reader', 'email' => 'reader@example.test', 'password' => 'password123', 'is_active' => true]);
            $reader->roles()->sync([$roles['accountant']->id]);
            $reader->forceFill(['branch_access_mode' => 'assigned'])->save();
            $reader->branches()->sync([$main->branch_id]);
            $accounts = app(AccountingProvisioner::class);
            $ledger = app(LedgerPostingService::class);
            $post = function (string $key, ?string $location, string $debit, string $credit, string $amount) use ($ledger, $accounts, $owner) {
                return $ledger->post(['business_date' => today()->toDateString(), 'source_type' => 'report-test', 'source_id' => $key, 'source_event' => 'test', 'idempotency_key' => $key, 'description' => $key, 'posted_by' => $owner->id], [
                    ['account' => $accounts->account($debit), 'stock_location_id' => $location, 'debit' => $amount],
                    ['account' => $accounts->account($credit), 'stock_location_id' => $location, 'credit' => $amount],
                ]);
            };
            $post('sale-a', $main->id, 'cash_on_hand', 'sales_revenue', '100');
            $post('cogs-a', $main->id, 'cost_of_goods_sold', 'inventory', '40');
            $post('sale-b', $destination->id, 'cash_on_hand', 'sales_revenue', '200');
            $post('cogs-b', $destination->id, 'cost_of_goods_sold', 'inventory', '80');
            $post('expense-a', $main->id, 'operating_expense', 'cash_on_hand', '10');
            $post('expense-hq', null, 'operating_expense', 'cash_on_hand', '7');
            $reverse = $post('expense-reversed', $main->id, 'operating_expense', 'cash_on_hand', '13');
            $ledger->reverse($reverse, 'Test reversal', $owner->id);
            $post('inventory-opening', null, 'inventory', 'accounts_payable', '150');
            $medicine = Medicine::query()->create(['medicine_code' => 'M1', 'brand_name' => 'Test medicine', 'sale_unit' => 'tablet']);
            $batch = ProductBatch::query()->create(['medicine_id' => $medicine->id, 'branch_id' => $main->branch_id, 'stock_location_id' => $main->id, 'batch_number' => 'L1', 'batch_key' => 'L1', 'status' => 'active', 'received_quantity' => 10, 'available_quantity' => 10, 'purchase_cost' => 3, 'sale_price' => 5]);
            $service = app(BranchTransferService::class);
            $transfer = $service->request($owner->id, ['source_location_id' => $main->id, 'destination_location_id' => $destination->id, 'lines' => [['source_batch_id' => $batch->id, 'quantity' => '4']]], 'report-transfer');
            $service->transition($owner->id, $transfer->id, 'approve', 'report-approve');
            $service->transition($owner->id, $transfer->id, 'dispatch', 'report-dispatch');
            $service->transition($owner->id, $transfer->id, 'receive', 'report-receive', [['line_id' => $transfer->lines->sole()->id, 'quantity' => '1']]);
            $report = app(BranchFinancialReport::class);
            $date = today()->toDateString();
            $full = $report->report($owner->id, $date, $date);
            $this->assertSame('300.0000', $full['total']['revenue']);
            $this->assertSame('120.0000', $full['total']['cogs']);
            $this->assertSame('180.0000', $full['total']['gross_profit']);
            $this->assertSame('17.0000', $full['total']['expenses']);
            $this->assertSame('163.0000', $full['total']['net_income']);
            $this->assertSame('283.0000', $full['total']['cash_balance']);
            $this->assertSame('21.0000', $full['total']['physical_stock_value']);
            $this->assertSame('9.0000', $full['total']['in_transit_value']);
            $this->assertSame('30.0000', $full['total']['total_stock_value']);
            $this->assertSame('150.0000', $full['payables']);
            $this->assertSame('0.0000', app(AccountingReportService::class)->inventoryReconciliation()['difference']);
            $scoped = $report->report($reader->id, $date, $date);
            $this->assertCount(1, $scoped['rows']);
            $this->assertSame('100.0000', $scoped['total']['revenue']);
            $this->assertSame('50.0000', $scoped['total']['net_income']);
            $this->assertSame('27.0000', $scoped['total']['total_stock_value']);
            $this->assertNull($scoped['payables']);

            return [$other, $reader];
        });
        $url = '/branches/reports';
        $this->onTenantDomain($tenant)->actingAs($owner)->get($url)->assertOk()->assertSee('Hidden Branch')->assertSee('163.0000');
        $this->actingAs($reader)->get($url)->assertOk()->assertDontSee('Hidden Branch')->assertSee('50.0000');
        $this->getJson($url.'?branch_id='.$other->id)->assertForbidden();
        $this->getJson($url.'/export?branch_id='.$other->id)->assertForbidden();
        $this->get($url.'/export')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8')->assertDontSee('Hidden Branch');
        $this->getJson('/reports')->assertForbidden();
        $this->getJson('/reports/export?type=sales')->assertForbidden();
        $this->getJson('/accounting')->assertForbidden();
        $this->actingAs($owner)->get($url.'?branch_id='.$main->branch_id)->assertOk()->assertDontSee('163.0000')->assertSee('50.0000');
        $this->get($url.'/export?branch_id='.$main->branch_id)->assertOk()->assertDontSee('Hidden Branch');
        $this->actingAs($reader);
        $tenant->run(fn () => $reader->branches()->detach());
        $this->get($url)->assertOk()->assertDontSee('Hidden Branch')->assertDontSee('50.0000');
    }
}
