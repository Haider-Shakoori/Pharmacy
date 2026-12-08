<?php

namespace Tests\Feature\Inventory;

use App\Models\Branch;
use App\Models\StockLocation;
use App\Models\Tenant;
use App\Services\Branches\BranchProvisioningService;
use App\Services\Inventory\HostedBranchProvisioner;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Subscriptions\TenantQuotaCapacityExceeded;
use App\Services\Subscriptions\TenantQuotaGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class HostedBranchProvisionerTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_policy_counts_default_and_does_not_allow_extra_branch(): void
    {
        config(['tenant_quotas.enabled' => true]);
        $tenant = $this->createTenant();

        $this->setProjectedBranchLimit($tenant, 1);
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);

        $tenant->run(function () use ($main): void {
            try {
                app(HostedBranchProvisioner::class)->create(['code' => 'NORTH', 'name' => 'North']);
                $this->fail('The active default already uses the only available slot.');
            } catch (TenantQuotaCapacityExceeded $exception) {
                $this->assertSame(1, $exception->limit);
            }

            $this->assertSame(1, Branch::count());
            $this->assertSame($main->branch_id, Branch::query()->sole()->id);
        });
    }

    public function test_legacy_null_has_no_cap_even_when_guard_is_available(): void
    {
        config(['tenant_quotas.enabled' => true]);
        $tenant = $this->createTenant();

        $tenant->run(function (): void {
            $provisioner = app(HostedBranchProvisioner::class);
            $provisioner->create(['code' => 'NORTH', 'name' => 'North']);
            $provisioner->create(['code' => 'SOUTH', 'name' => 'South']);

            $this->assertSame(2, Branch::count());
        });
    }

    public function test_lower_allowance_preserves_existing_default_and_reuses_stock(): void
    {
        config(['tenant_quotas.enabled' => true]);
        $tenant = $this->createTenant();

        $this->setProjectedBranchLimit($tenant, 1);
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);

        $this->setProjectedBranchLimit($tenant, 0);
        $again = app(InventoryProvisioner::class)->ensureDefaults($tenant);

        $this->assertSame($main->id, $again->id);
        $tenant->run(function () use ($main): void {
            $branch = Branch::query()->sole();
            $this->assertSame($main->branch_id, $branch->id);
            $this->assertTrue($branch->is_active);
            $this->assertSame(1, StockLocation::count());
        });
    }

    public function test_disabled_guard_keeps_existing_workflow_even_without_tenant_quota_table(): void
    {
        config(['tenant_quotas.enabled' => false]);
        $tenant = $this->createTenant();

        $tenant->run(function (): void {
            DB::connection(TenantQuotaGuard::CONNECTION)->getSchemaBuilder()->dropIfExists(TenantQuotaGuard::TABLE);
            $provisioner = app(HostedBranchProvisioner::class);
            $provisioner->create(['code' => 'NORTH', 'name' => 'North']);
            $this->assertSame(1, Branch::count());
        });

        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $this->assertSame('MAIN', $main->code);
    }

    public function test_branch_creation_and_default_provisioning_cannot_bypass_a_hold_when_flag_is_off(): void
    {
        config(['tenant_quotas.enabled' => false]);
        $tenant = $this->createTenant();
        $tenant->run(function () use ($tenant): void {
            DB::connection('tenant')->table('tenant_entitlement_rehearsal_holds')->insert([
                'id' => 1,
                'tenant_id' => (string) $tenant->getTenantKey(),
                'publication_id' => '01J00000000000000000000001',
                'plan_digest' => str_repeat('a', 64),
            ]);
            foreach ([
                fn () => app(HostedBranchProvisioner::class)->create(['code' => 'NORTH', 'name' => 'North']),
                fn () => app(InventoryProvisioner::class)->ensureDefaults($tenant),
            ] as $attempt) {
                try {
                    $attempt();
                    self::fail('The committed hold must block provisioning.');
                } catch (LogicException $exception) {
                    self::assertStringContainsString('fully released rollout', $exception->getMessage());
                }
            }
            self::assertSame(0, Branch::query()->count());
            self::assertSame(0, StockLocation::query()->count());
        });
    }

    public function test_branch_web_service_uses_projected_quota_and_creates_non_global_main_atomically(): void
    {
        config(['tenant_quotas.enabled' => true]);
        $tenant = $this->createTenant();
        $this->setProjectedBranchLimit($tenant, 2);
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $tenant->run(function () use ($main): void {
            $service = app(BranchProvisioningService::class);
            $this->assertSame(2, $service->limit());
            $branch = $service->create(['code' => 'NORTH', 'name' => 'North']);
            $this->assertSame('MAIN', $branch->locations()->sole()->code);
            $this->assertFalse($branch->locations()->sole()->is_default);
            $this->assertSame($main->id, StockLocation::query()->where('is_default', true)->sole()->id);
            $this->assertSame(2, $service->usage());
            try {
                $service->create(['code' => 'SOUTH', 'name' => 'South']);
                $this->fail('Projected branch capacity must not be bypassed.');
            } catch (TenantQuotaCapacityExceeded $exception) {
                $this->assertSame(2, $exception->limit);
            }
            $this->assertSame(2, Branch::query()->count());
            $this->assertSame(2, StockLocation::query()->count());
        });
    }

    private function setProjectedBranchLimit(Tenant $tenant, int $limit): void
    {
        $tenant->run(static fn () => DB::connection(TenantQuotaGuard::CONNECTION)
            ->table(TenantQuotaGuard::TABLE)
            ->where('id', 1)
            ->update(['active_quota_policy' => json_encode([
                'schema_version' => 1,
                'entitlement_version' => 1,
                'max_active_users' => 1,
                'max_branches' => $limit,
            ], JSON_THROW_ON_ERROR)]));
    }
}
