<?php

namespace Tests\Feature;

use App\Services\Subscriptions\TenantQuotaCapacityExceeded;
use App\Services\Subscriptions\TenantQuotaGuard;
use App\Services\Subscriptions\TenantQuotaResource;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class TenantQuotaGuardTest extends TestCase
{
    private mixed $priorFacadeApplication;

    private Connection $tenant;

    private Connection $central;

    private TenantQuotaGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();

        $manager = $this->database(':memory:');
        $manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'central');
        $this->tenant = $manager->getConnection('tenant');
        $this->central = $manager->getConnection('central');
        $this->guard = new TenantQuotaGuard;

        $this->priorFacadeApplication = DB::getFacadeApplication();
        $container = new Container;
        $container->instance('db', $manager->getDatabaseManager());
        DB::clearResolvedInstance('db');
        DB::setFacadeApplication($container);

        $this->createResourceTables($this->tenant);
        $migration = require __DIR__.'/../../database/migrations/tenant/2026_12_05_140000_create_tenant_quota_state_table.php';
        $migration->up();
    }

    protected function tearDown(): void
    {
        DB::clearResolvedInstance('db');
        DB::setFacadeApplication($this->priorFacadeApplication);
        $this->tenant->disconnect();
        $this->central->disconnect();

        parent::tearDown();
    }

    public function test_migration_initializes_only_the_tenant_and_legacy_remains_unlimited(): void
    {
        self::assertFalse($this->central->getSchemaBuilder()->hasTable('tenant_quota_state'));
        self::assertSame(1, $this->tenant->table('tenant_quota_state')->count());
        self::assertNull($this->tenant->table('tenant_quota_state')->value('active_quota_policy'));

        $this->change($this->tenant, TenantQuotaResource::User, 'owner', true);
        $this->change($this->tenant, TenantQuotaResource::User, 'second', true);

        self::assertSame(2, $this->occupancy($this->tenant, TenantQuotaResource::User));
        self::assertNull($this->tenant->table('tenant_quota_state')->value('active_quota_policy'));
    }

    public function test_owner_and_all_active_users_count_and_only_reactivation_consumes_a_slot(): void
    {
        $this->setPolicy($this->tenant, 1, 0);
        $this->change($this->tenant, TenantQuotaResource::User, 'owner', true);
        $this->change($this->tenant, TenantQuotaResource::User, 'owner', true);
        $this->change($this->tenant, TenantQuotaResource::User, 'employee', false);

        $this->assertCapacityDenied($this->tenant, TenantQuotaResource::User, 'employee', 1);
        self::assertSame(1, $this->occupancy($this->tenant, TenantQuotaResource::User));

        $this->change($this->tenant, TenantQuotaResource::User, 'owner', false);
        $this->change($this->tenant, TenantQuotaResource::User, 'employee', true);
        self::assertSame(1, $this->occupancy($this->tenant, TenantQuotaResource::User));
        self::assertSame(2, $this->tenant->table('users')->count());
    }

    public function test_branch_reduction_does_not_modify_existing_records_and_zero_blocks_increases(): void
    {
        $this->setPolicy($this->tenant, 2, 2);
        $this->change($this->tenant, TenantQuotaResource::Branch, 'default', true);
        $this->change($this->tenant, TenantQuotaResource::Branch, 'north', true);

        $this->setPolicy($this->tenant, 2, 0, 2);
        $this->assertCapacityDenied($this->tenant, TenantQuotaResource::Branch, 'south', 0);
        self::assertSame(2, $this->occupancy($this->tenant, TenantQuotaResource::Branch));
        $this->change($this->tenant, TenantQuotaResource::Branch, 'north', false);
        self::assertSame(1, $this->occupancy($this->tenant, TenantQuotaResource::Branch));
        self::assertSame(2, $this->tenant->table('branches')->count());

        $this->setPolicy($this->tenant, 2, 2, 3);
        $this->change($this->tenant, TenantQuotaResource::Branch, 'north', true);
        self::assertSame(2, $this->occupancy($this->tenant, TenantQuotaResource::Branch));
    }

    public function test_create_checks_capacity_before_invoking_the_generated_identifier_callback(): void
    {
        $this->setPolicy($this->tenant, 1, 0);

        $newRecord = static function (Connection $db, string $id, bool $active): string {
            $db->table('users')->insert(['id' => $id, 'is_active' => $active]);

            return $id;
        };
        $create = fn (bool $active, string $id) => $this->tenant->transaction(fn () => $this->guard->create(
            $this->tenant,
            TenantQuotaResource::User,
            $active,
            static fn (Connection $db): string => $newRecord($db, $id, $active),
        ));

        self::assertSame('owner', $create(true, 'owner'));
        self::assertSame('inactive', $create(false, 'inactive'));

        try {
            $this->tenant->transaction(fn () => $this->guard->create(
                $this->tenant,
                TenantQuotaResource::User,
                true,
                static fn () => self::fail('Quota denial must come before the insert callback.'),
            ));
            self::fail('The active slot was already occupied.');
        } catch (TenantQuotaCapacityExceeded $exception) {
            self::assertSame(1, $exception->limit);
        }

        self::assertSame(2, $this->tenant->table('users')->count());
        self::assertSame(1, $this->occupancy($this->tenant, TenantQuotaResource::User));
    }

    public function test_create_requires_a_persisted_result_in_the_declared_state(): void
    {
        try {
            $this->tenant->transaction(fn () => $this->guard->create(
                $this->tenant,
                TenantQuotaResource::User,
                false,
                static function (Connection $db): string {
                    $db->table('users')->insert(['id' => 'unexpected', 'is_active' => false]);

                    return 'different-id';
                },
            ));
            self::fail('A create callback must return the actual persisted key.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('declared resource state', $exception->getMessage());
        }

        self::assertSame(0, $this->tenant->table('users')->count());
    }

    public function test_outer_transaction_rolls_back_implemented_write_and_restores_capacity(): void
    {
        $this->setPolicy($this->tenant, 1, 0);

        try {
            $this->tenant->transaction(function (): void {
                $this->guard->transition($this->tenant, TenantQuotaResource::User, 'owner', true, static function (Connection $db): void {
                    $db->table('users')->insert(['id' => 'owner', 'is_active' => true]);
                    throw new RuntimeException('abort business transaction');
                });
            });
            self::fail('A failed mutation must roll back.');
        } catch (RuntimeException $exception) {
            self::assertSame('abort business transaction', $exception->getMessage());
        }

        self::assertSame(0, $this->tenant->table('users')->count());
        $this->change($this->tenant, TenantQuotaResource::User, 'next', true);
        self::assertSame(1, $this->occupancy($this->tenant, TenantQuotaResource::User));
    }

    public function test_declared_state_mismatch_rolls_back(): void
    {
        try {
            $this->tenant->transaction(function (): void {
                $this->guard->transition($this->tenant, TenantQuotaResource::User, 'owner', false, static function (Connection $db): void {
                    $db->table('users')->insert(['id' => 'owner', 'is_active' => true]);
                });
            });
            self::fail('A mutation must match its declared resulting state.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('declared resource state', $exception->getMessage());
        }

        self::assertSame(0, $this->tenant->table('users')->count());
    }

    public function test_wrong_connection_missing_or_nested_transactions_fail_before_mutation(): void
    {
        $mutation = static fn () => self::fail('Mutation must not be invoked outside the allowed scope.');
        $call = fn (Connection $db) => $this->guard->transition($db, TenantQuotaResource::User, 'owner', true, $mutation);

        foreach ([
            fn () => $call($this->tenant),
            fn () => $this->central->transaction(fn () => $call($this->central)),
            fn () => $this->tenant->transaction(fn () => $this->tenant->transaction(fn () => $call($this->tenant))),
        ] as $run) {
            try {
                $run();
                self::fail('Invalid quota transaction scope was accepted.');
            } catch (LogicException $exception) {
                self::assertStringContainsString('named tenant connection', $exception->getMessage());
            }
        }
    }

    public function test_nonlegacy_corruption_does_not_enable_acquisition_but_release_still_works(): void
    {
        $this->change($this->tenant, TenantQuotaResource::User, 'owner', true);
        $this->tenant->table('tenant_quota_state')->update(['active_quota_policy' => '{}']);
        $this->change($this->tenant, TenantQuotaResource::User, 'owner', false);
        self::assertSame(0, $this->occupancy($this->tenant, TenantQuotaResource::User));

        $this->expectException(InvalidArgumentException::class);
        $this->change($this->tenant, TenantQuotaResource::User, 'owner', true);
    }

    public function test_sqlite_writers_cannot_both_take_the_last_slot(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'quota-test-');
        self::assertIsString($path);
        $first = $this->database($path)->getConnection('tenant');
        $second = $this->database($path)->getConnection('tenant');

        try {
            $first->statement('PRAGMA busy_timeout=0');
            $second->statement('PRAGMA busy_timeout=0');
            $this->createResourceTables($first);
            $first->getSchemaBuilder()->create('tenant_quota_state', function (Blueprint $table): void {
                $table->unsignedTinyInteger('id')->primary();
                $table->json('active_quota_policy')->nullable();
            });
            $first->table('tenant_quota_state')->insert(['id' => 1]);
            $this->setPolicy($first, 1, 0);

            $first->transaction(function () use ($first, $second): void {
                $this->guard->transition($first, TenantQuotaResource::User, 'first', true, function (Connection $db) use ($second): void {
                    try {
                        $this->change($second, TenantQuotaResource::User, 'second', true);
                        self::fail('The competing SQLite writer must not proceed before the first commits.');
                    } catch (QueryException $exception) {
                        self::assertSame(5, $exception->errorInfo[1]); // SQLITE_BUSY
                    }

                    $db->table('users')->insert(['id' => 'first', 'is_active' => true]);
                });
            });

            $this->assertCapacityDenied($second, TenantQuotaResource::User, 'second', 1);
            self::assertSame(1, $this->occupancy($first, TenantQuotaResource::User));
        } finally {
            $first->disconnect();
            $second->disconnect();
            unlink($path);
        }
    }

    private function database(string $path): Manager
    {
        $manager = new Manager;
        $manager->addConnection(['driver' => 'sqlite', 'database' => $path], 'tenant');

        return $manager;
    }

    private function createResourceTables(Connection $connection): void
    {
        foreach (TenantQuotaResource::cases() as $resource) {
            $connection->getSchemaBuilder()->create($resource->value, function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->boolean('is_active');
            });
        }
    }

    private function setPolicy(Connection $db, int $users, int $branches, int $revision = 1): void
    {
        $db->table('tenant_quota_state')->where('id', 1)->update([
            'active_quota_policy' => json_encode([
                'schema_version' => 1,
                'entitlement_version' => $revision,
                'max_active_users' => $users,
                'max_branches' => $branches,
            ], JSON_THROW_ON_ERROR),
        ]);
    }

    private function change(Connection $db, TenantQuotaResource $resource, string $id, bool $active): void
    {
        $db->transaction(fn () => $this->guard->transition($db, $resource, $id, $active, static fn (Connection $tenant) => $tenant
            ->table($resource->value)
            ->updateOrInsert(['id' => $id], ['is_active' => $active])));
    }

    private function occupancy(Connection $db, TenantQuotaResource $resource): int
    {
        return $db->table($resource->value)->where('is_active', true)->count();
    }

    private function assertCapacityDenied(Connection $db, TenantQuotaResource $resource, string $id, int $limit): void
    {
        try {
            $this->change($db, $resource, $id, true);
            self::fail('The transition must not exceed the permitted occupancy.');
        } catch (TenantQuotaCapacityExceeded $exception) {
            self::assertSame($resource, $exception->resource);
            self::assertSame($limit, $exception->limit);
        }
    }
}
