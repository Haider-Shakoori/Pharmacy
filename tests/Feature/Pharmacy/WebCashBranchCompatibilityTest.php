<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Branch;
use App\Models\CashSafe;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\User;
use App\Services\Access\RbacProvisioner;
use App\Services\Accounting\AccountingProvisioner;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Subscriptions\TrialProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebCashBranchCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_cash_operations_reject_foreign_locations(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant();
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        app(TrialProvisioner::class)->provision($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'cash-branch@example.test', 'password123');
        [$local, $foreign, $other, $expenseAccount, $paymentAccount] = $tenant->run(function () use ($owner, $main): array {
            $branch = Branch::query()->create(['code' => 'B2', 'name' => 'Other', 'is_active' => true]);
            $other = $branch->locations()->create(['code' => 'MAIN', 'name' => 'Other stock', 'kind' => 'store', 'is_active' => true]);
            $local = CashSafe::query()->create(['stock_location_id' => $main->id, 'code' => 'LOCAL', 'name' => 'Local safe', 'is_active' => true]);
            $foreign = CashSafe::query()->create(['stock_location_id' => $other->id, 'code' => 'FOREIGN', 'name' => 'Foreign safe', 'is_active' => true]);
            $user = User::query()->findOrFail($owner->id);
            $user->forceFill(['branch_access_mode' => 'assigned'])->save();
            $user->branches()->sync([$main->branch_id]);
            app(AccountingProvisioner::class)->ensureDefaults();
            $expenseAccount = LedgerAccount::query()->where('type', 'expense')->firstOrFail();
            $paymentAccount = app(AccountingProvisioner::class)->account('cash_on_hand');

            return [$local, $foreign, $other, $expenseAccount, $paymentAccount];
        });
        $this->onTenantDomain($tenant)->actingAs($owner);
        $this->get('/safe')->assertOk()->assertSee('Local safe')->assertDontSee('Foreign safe');
        $this->get('/safe?safe='.$foreign->id)->assertForbidden();
        $movement = ['movement_type' => 'owner_deposit', 'amount' => 20, 'reason' => 'Test', 'idempotency_key' => 'branch-safe-key'];
        $this->post('/safe/'.$foreign->id.'/movements', $movement)->assertForbidden();
        $this->post('/safe/'.$local->id.'/movements', $movement)->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/safe/'.$local->id.'/movements', [...$movement, 'amount' => 21])->assertConflict();
        $this->get('/accounting/expenses')->assertOk()->assertDontSee('Other stock');
        $data = ['expense_account_id' => $expenseAccount->id, 'payment_account_id' => $paymentAccount->id, 'stock_location_id' => $other->id, 'business_date' => today()->toDateString(), 'currency' => 'AFN', 'amount' => 5, 'idempotency_key' => 'branch-expense-key'];
        $this->post('/accounting/expenses', $data)->assertForbidden();
        $this->post('/accounting/expenses', [...$data, 'stock_location_id' => $main->id])->assertRedirect()->assertSessionHasNoErrors();
        $expense = $tenant->run(fn () => Expense::query()->where('idempotency_key', 'branch-expense-key')->sole());
        $tenant->run(fn () => User::query()->findOrFail($owner->id)->branches()->sync([$other->branch_id]));
        $this->post('/accounting/expenses/'.$expense->id.'/reverse', ['reason' => 'Not authorized'])->assertForbidden();
    }
}
