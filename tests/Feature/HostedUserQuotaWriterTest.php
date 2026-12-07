<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Subscriptions\HostedUserQuotaWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class HostedUserQuotaWriterTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_limit_counts_existing_owner_and_allows_deactivation_then_reactivation(): void
    {
        config(['tenant_quotas.enabled' => true]);
        $tenant = $this->createTenant();

        $tenant->run(function (): void {
            $role = Role::query()->create(['name' => 'Owner', 'code' => 'owner', 'is_system' => true]);
            $writer = app(HostedUserQuotaWriter::class);
            $owner = $writer->create($this->attributes('owner', true), [$role->id]);

            $this->activateTenantPolicy(1);

            $inactive = $writer->create($this->attributes('employee', false), [$role->id]);
            self::assertIsInt($owner->id);
            self::assertIsInt($inactive->id);
            self::assertFalse($inactive->is_active);
            self::assertSame([$role->id], $inactive->roles()->pluck('roles.id')->all());

            $this->assertCapacityDenied(fn () => $writer->create($this->attributes('extra', true), [$role->id]));
            self::assertSame(2, User::query()->count());

            $this->assertCapacityDenied(fn () => $writer->update($inactive, ['is_active' => true], [$role->id]));
            self::assertFalse($inactive->fresh()->is_active);

            $writer->update($owner, ['is_active' => false], [$role->id]);
            $writer->update($inactive, ['is_active' => true], [$role->id]);

            self::assertFalse($owner->fresh()->is_active);
            self::assertTrue($inactive->fresh()->is_active);
            self::assertSame(1, User::query()->where('is_active', true)->count());
            self::assertSame(2, User::query()->count());
        });
    }

    public function test_committed_rollout_hold_blocks_real_user_writes_even_when_compatibility_flag_is_off(): void
    {
        config(['tenant_quotas.enabled' => false]);
        $tenant = $this->createTenant();

        $tenant->run(function () use ($tenant): void {
            $role = Role::query()->create(['name' => 'Owner', 'code' => 'owner', 'is_system' => true]);
            $writer = app(HostedUserQuotaWriter::class);
            $owner = $writer->create($this->attributes('owner', true), [$role->id]);
            DB::connection('tenant')->table('tenant_entitlement_rehearsal_holds')->insert([
                'id' => 1,
                'tenant_id' => (string) $tenant->getTenantKey(),
                'publication_id' => '01J00000000000000000000001',
                'plan_digest' => str_repeat('a', 64),
            ]);

            foreach ([
                fn () => $writer->create($this->attributes('employee', true), [$role->id]),
                fn () => $writer->update($owner, ['is_active' => false], [$role->id]),
            ] as $mutation) {
                try {
                    $mutation();
                    self::fail('A committed hold must block the actual user writer.');
                } catch (LogicException $exception) {
                    self::assertStringContainsString('fully released rollout', $exception->getMessage());
                }
            }

            self::assertSame(1, User::query()->count());
            self::assertTrue($owner->fresh()->is_active);
            self::assertSame([$role->id], $owner->roles()->pluck('roles.id')->all());
        });
    }

    public function test_disabled_hosted_integration_needs_no_quota_state_for_legacy_tenant(): void
    {
        config(['tenant_quotas.enabled' => false]);
        $tenant = $this->createTenant();

        $tenant->run(function (): void {
            DB::connection('tenant')->getSchemaBuilder()->drop('tenant_quota_state');
            $role = Role::query()->create(['name' => 'Owner', 'code' => 'owner', 'is_system' => true]);
            $writer = app(HostedUserQuotaWriter::class);

            $user = $writer->create($this->attributes('owner', true), [$role->id]);
            $writer->update($user, ['is_active' => false], [$role->id]);

            self::assertFalse($user->fresh()->is_active);
            self::assertSame([$role->id], $user->roles()->pluck('roles.id')->all());
        });
    }

    public function test_missing_quota_schema_cannot_enable_legacy_writes_for_a_held_tenant(): void
    {
        config(['tenant_quotas.enabled' => false]);
        $tenant = $this->createTenant();

        $tenant->run(function () use ($tenant): void {
            $db = DB::connection('tenant');
            $db->table('tenant_entitlement_rehearsal_holds')->insert([
                'id' => 1,
                'tenant_id' => (string) $tenant->getTenantKey(),
                'publication_id' => '01J00000000000000000000001',
                'plan_digest' => str_repeat('a', 64),
            ]);
            $db->getSchemaBuilder()->drop('tenant_quota_state');

            try {
                app(HostedUserQuotaWriter::class)->create($this->attributes('not-created', true), []);
                self::fail('The missing schema must not turn protected writes into legacy writes.');
            } catch (LogicException $exception) {
                self::assertStringContainsString('protected tenant', $exception->getMessage());
            }
            self::assertSame(0, User::query()->count());
        });
    }

    public function test_writer_requires_an_initialized_tenant_even_when_compatibility_flag_is_off(): void
    {
        config(['tenant_quotas.enabled' => false]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('active tenant context');

        app(HostedUserQuotaWriter::class)->create($this->attributes('owner', true), []);
    }

    public function test_writer_reuses_one_existing_tenant_transaction(): void
    {
        config(['tenant_quotas.enabled' => true]);
        $tenant = $this->createTenant();

        $tenant->run(function (): void {
            $role = Role::query()->create(['name' => 'Owner', 'code' => 'owner', 'is_system' => true]);
            $writer = app(HostedUserQuotaWriter::class);
            $this->activateTenantPolicy(1);

            DB::connection('tenant')->transaction(function () use ($role, $writer): void {
                $user = $writer->create($this->attributes('owner', true), [$role->id]);
                $writer->update($user, ['is_active' => false], [$role->id]);

                self::assertSame(1, DB::connection('tenant')->transactionLevel());
            });

            self::assertSame(1, User::query()->count());
            self::assertSame(0, User::query()->where('is_active', true)->count());
        });
    }

    private function attributes(string $label, bool $active): array
    {
        return ['name' => ucfirst($label), 'email' => $label.'@example.test', 'password' => 'synthetic-password', 'is_active' => $active];
    }

    private function activateTenantPolicy(int $limit): void
    {
        DB::connection('tenant')->table('tenant_quota_state')->where('id', 1)->update([
            'active_quota_policy' => json_encode([
                'schema_version' => 1,
                'entitlement_version' => 1,
                'max_active_users' => $limit,
                'max_branches' => 0,
            ], JSON_THROW_ON_ERROR),
        ]);
    }

    private function assertCapacityDenied(callable $mutation): void
    {
        try {
            $mutation();
            self::fail('The active user limit must be enforced.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('is_active', $exception->errors());
        }
    }
}
