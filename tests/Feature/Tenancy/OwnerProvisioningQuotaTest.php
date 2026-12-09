<?php

namespace Tests\Feature\Tenancy;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Access\RbacProvisioner;
use App\Services\Subscriptions\TenantQuotaCapacityExceeded;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class OwnerProvisioningQuotaTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_owner_uses_existing_quota_even_when_compatibility_flag_is_off(): void
    {
        config(['tenant_quotas.enabled' => false]);
        $tenant = $this->createTenant();
        $this->setQuota($tenant, 1);
        $rbac = app(RbacProvisioner::class);

        $owner = $rbac->provisionOwner($tenant, 'Initial owner', 'OWNER@example.test', 'initial-test-password');
        $retry = $rbac->provisionOwner($tenant, 'Ignored retry name', 'owner@example.test', 'ignored-test-password');

        self::assertSame($owner->id, $retry->id);
        $tenant->run(function () use ($owner): void {
            $stored = User::query()->findOrFail($owner->id);
            self::assertSame('Initial owner', $stored->name);
            self::assertSame('owner@example.test', $stored->email);
            self::assertTrue(Hash::check('initial-test-password', $stored->password));
            self::assertFalse(Hash::check('ignored-test-password', $stored->password));
            self::assertSame(['owner'], $stored->roles()->pluck('roles.code')->all());
        });

        try {
            $rbac->provisionOwner($tenant, 'Second owner', 'other@example.test', 'another-test-password');
            self::fail('A new active owner must not exceed the published limit.');
        } catch (TenantQuotaCapacityExceeded $exception) {
            self::assertSame(1, $exception->limit);
        }

        $tenant->run(function (): void {
            self::assertSame(1, User::query()->where('is_active', true)->count());
            self::assertSame(1, User::query()->count());
        });
    }

    public function test_inactive_owner_retry_does_not_reactivate_or_replace_credentials(): void
    {
        config(['tenant_quotas.enabled' => true]);
        $tenant = $this->createTenant();
        $rbac = app(RbacProvisioner::class);
        $owner = $rbac->provisionOwner($tenant, 'Inactive owner', 'inactive@example.test', 'original-test-password');

        $tenant->run(function () use ($owner): void {
            User::query()->findOrFail($owner->id)->update(['is_active' => false]);
        });
        $rbac->provisionOwner($tenant, 'Active member', 'active@example.test', 'active-test-password');
        $this->setQuota($tenant, 1);

        $retry = $rbac->provisionOwner($tenant, 'Ignored retry', 'inactive@example.test', 'ignored-test-password');

        $tenant->run(function () use ($owner, $retry): void {
            self::assertSame($owner->id, $retry->id);
            $stored = User::query()->findOrFail($owner->id);
            self::assertFalse($stored->is_active);
            self::assertSame('Inactive owner', $stored->name);
            self::assertTrue(Hash::check('original-test-password', $stored->password));
            self::assertSame(['owner'], $stored->roles()->pluck('roles.code')->all());
            self::assertSame(1, User::query()->where('is_active', true)->count());
        });
    }

    public function test_legacy_owner_provisioning_without_quota_table_keeps_first_or_create_semantics(): void
    {
        config(['tenant_quotas.enabled' => false]);
        $tenant = $this->createTenant();
        $tenant->run(function (): void {
            DB::connection('tenant')->getSchemaBuilder()->drop('tenant_quota_state');
        });
        $rbac = app(RbacProvisioner::class);

        $owner = $rbac->provisionOwner($tenant, 'Legacy owner', 'legacy@example.test', 'legacy-test-password');
        $retry = $rbac->provisionOwner($tenant, 'Ignored name', 'legacy@example.test', 'ignored-test-password');

        $tenant->run(function () use ($owner, $retry): void {
            self::assertSame($owner->id, $retry->id);
            self::assertSame(1, User::query()->count());
            self::assertTrue(Role::query()->where('code', 'owner')->exists());
            $stored = User::query()->findOrFail($owner->id);
            self::assertTrue(Hash::check('legacy-test-password', $stored->password));
            self::assertSame(['owner'], $stored->roles()->pluck('roles.code')->all());
        });
    }

    private function setQuota(Tenant $tenant, int $limit): void
    {
        $tenant->run(function () use ($limit): void {
            DB::connection('tenant')->table('tenant_quota_state')->where('id', 1)->update([
                'active_quota_policy' => json_encode([
                    'schema_version' => 1,
                    'entitlement_version' => 1,
                    'max_active_users' => $limit,
                    'max_branches' => 0,
                ], JSON_THROW_ON_ERROR),
            ]);
        });
    }
}
