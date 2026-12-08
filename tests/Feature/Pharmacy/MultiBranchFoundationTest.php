<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Branch;
use App\Models\Plan;
use App\Models\StockLocation;
use App\Models\User;
use App\Services\Access\BranchAccess;
use App\Services\Access\RbacProvisioner;
use App\Services\Branches\BranchAccessPolicy;
use App\Services\Branches\BranchAssignmentService;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Subscriptions\TrialProvisioner;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MultiBranchFoundationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_subscription_quota_counts_main_and_creates_usable_stock_location(): void
    {
        $tenant = $this->createTenant();
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        app(TrialProvisioner::class)->provision($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@example.test', 'password123');
        $request = ['code' => 'B2', 'name' => 'Second branch', 'address' => 'Kabul'];
        $this->onTenantDomain($tenant)->actingAs($owner)->post('/inventory/branches', $request)->assertForbidden();
        Plan::query()->where('code', 'TRIAL')->update(['max_branches' => 2]);
        $this->onTenantDomain($tenant)->actingAs($owner)->post('/inventory/branches', $request)->assertRedirect();
        $this->onTenantDomain($tenant)->actingAs($owner)->post('/inventory/branches', ['code' => 'B3', 'name' => 'Third branch'])->assertForbidden();
        $tenant->run(function () use ($main): void {
            $this->assertSame(2, Branch::query()->count());
            $branch = Branch::query()->where('code', 'B2')->sole();
            $this->assertSame('MAIN', $branch->locations()->sole()->code);
            $this->assertFalse($branch->locations()->sole()->is_default);
            $this->assertSame($main->id, StockLocation::query()->where('is_default', true)->sole()->id);
            $branch->update(['is_active' => false]);
        });
        $this->onTenantDomain($tenant)->actingAs($owner)->post('/inventory/branches', ['code' => 'B3', 'name' => 'Third branch'])->assertForbidden();
    }

    public function test_web_scope_uses_current_user_permissions_and_active_locations(): void
    {
        $tenant = $this->createTenant();
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        app(TrialProvisioner::class)->provision($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@example.test', 'password123');
        $path = '/access/branch-scope';
        $first = $this->onTenantDomain($tenant)->actingAs($owner)->getJson($path.'?user_id=999')
            ->assertOk()->assertJsonPath('data.tenant_id', $tenant->id)
            ->assertJsonPath('data.user_id', (string) $owner->id)
            ->assertJsonPath('data.location_ids', [$main->id])
            ->assertJsonPath('data.offline_authorized', false);
        $tenant->run(function () use ($owner): void {
            User::query()->findOrFail($owner->id)->roles()->detach();
        });
        $after = $this->onTenantDomain($tenant)->actingAs($owner)->getJson($path)->assertOk()
            ->assertJsonPath('data.permissions', []);
        $this->assertNotSame($first->json('data.revision'), $after->json('data.revision'));
        $tenant->run(fn () => StockLocation::query()->whereKey($main->id)->update(['is_active' => false]));
        $this->onTenantDomain($tenant)->actingAs($owner)->getJson($path)->assertOk()->assertJsonPath('data.location_ids', []);
    }

    public function test_legacy_scope_helper_fails_closed_for_unknown_modes_and_inactive_users(): void
    {
        $tenant = $this->createTenant();
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'scope-owner@example.test', 'password123');
        $tenant->run(function () use ($main, $owner): void {
            $user = User::query()->findOrFail($owner->id);
            $user->branches()->sync([$main->branch_id]);
            $user->forceFill(['branch_access_mode' => 'unknown', 'branch_access_restricted' => false])->save();
            $this->assertSame(0, BranchAccess::locations($user->fresh())->count());
            $this->assertSame(0, app(BranchAccessPolicy::class)->locations($user->fresh())->count());
            $user->forceFill(['branch_access_mode' => 'all', 'is_active' => false])->save();
            $this->assertSame(0, BranchAccess::locations($user->fresh())->count());
            $this->assertSame(0, app(BranchAccessPolicy::class)->locations($user->fresh())->count());
        });
    }

    public function test_draft_assignments_and_policy_are_tenant_local_and_deny_unassigned_locations(): void
    {
        $tenant = $this->createTenant();
        $other = $this->createTenant();
        $foreignLocation = app(InventoryProvisioner::class)->ensureDefaults($other);
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@example.test', 'password123');
        $this->assertFalse(Schema::connection('central')->hasTable('branch_user'));
        $tenant->run(function () use ($main, $foreignLocation, $owner): void {
            $otherBranch = Branch::query()->create(['code' => 'B2', 'name' => 'Branch Two', 'is_active' => true]);
            $otherLocation = $otherBranch->locations()->create(['code' => 'MAIN', 'name' => 'Branch Two Stock', 'kind' => 'store', 'is_active' => true]);
            $cashier = User::query()->create(['name' => 'Cashier', 'email' => 'cashier@example.test', 'password' => 'password123', 'is_active' => true])->refresh();
            $owner = User::query()->findOrFail($owner->id);
            $policy = app(BranchAccessPolicy::class);
            $assign = app(BranchAssignmentService::class);
            $this->assertSame('all', $cashier->branch_access_mode);
            $this->assertEqualsCanonicalizing([$main->id, $otherLocation->id], $policy->locations($cashier)->pluck('id')->all());
            foreach ([$foreignLocation->branch_id, 'missing'] as $invalid) {
                try {
                    $assign->saveDraft($owner, $cashier, 'assigned', [$invalid]);
                    $this->fail('Foreign or missing branch accepted.');
                } catch (ValidationException) {
                    $this->assertSame('all', $cashier->fresh()->branch_access_mode);
                }
            }
            try {
                $assign->saveDraft($cashier, $cashier, 'all', []);
                $this->fail('Unauthorized assignment accepted.');
            } catch (AuthorizationException) {
            }
            $assign->saveDraft($owner, $cashier, 'assigned', [$otherBranch->id]);
            $cashier->refresh();
            $this->assertSame('all', $cashier->branch_access_mode);
            $this->assertSame(0, $cashier->branches()->count());
            $this->assertSame([$otherBranch->id], json_decode(DB::table('branch_assignment_drafts')->where('user_id', $cashier->id)->value('branch_ids'), true));
            // Simulate an explicitly activated assignment in the test database.
            $cashier->forceFill(['branch_access_mode' => 'assigned', 'branch_access_restricted' => true])->save();
            $cashier->branches()->sync([$otherBranch->id]);
            $this->assertSame([$otherLocation->id], $policy->locations($cashier)->pluck('id')->all());
            $policy->assertLocation($cashier, $otherLocation->id);
            try {
                $policy->assertLocation($cashier, $main->id);
                $this->fail('Unassigned location accepted.');
            } catch (AuthorizationException) {
            }
            $otherBranch->update(['is_active' => false]);
            $this->assertSame(0, $policy->locations($cashier)->count());
            $assign->saveDraft($owner, $cashier, 'all', []);
            $this->assertSame('assigned', $cashier->fresh()->branch_access_mode);
            $this->assertSame(0, $policy->locations($cashier->fresh())->count());
            $cashier->forceFill(['branch_access_mode' => 'all', 'branch_access_restricted' => false])->save();
            $cashier->branches()->sync([]);
            $this->assertSame([$main->id], $policy->locations($cashier->fresh())->pluck('id')->all());
            $this->assertSame(0, $cashier->branches()->count());
        });
    }
}
