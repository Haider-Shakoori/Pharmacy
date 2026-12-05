<?php

namespace Tests\Feature;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;

class SubscriptionEntitlementMigrationTest extends TestCase
{
    public function test_additive_migration_and_empty_schema_rollback_preserve_current_records(): void
    {
        // An isolated, in-memory central schema. No application or configured DB is booted.
        $db = new Manager;
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $connection = $db->getConnection();
        $schema = $connection->getSchemaBuilder();

        $schema->create('plans', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->unsignedInteger('price');
            $table->string('currency');
        });
        $schema->create('subscriptions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('plan_id');
            $table->string('ends_at');
        });
        $existingPlan = ['id' => 'legacy-plan', 'price' => 5000, 'currency' => 'AFN'];
        $existingSubscription = ['id' => 'legacy-contract', 'plan_id' => 'legacy-plan', 'ends_at' => '2027-09-27T00:00:00Z'];
        $connection->table('plans')->insert($existingPlan);
        $connection->table('subscriptions')->insert($existingSubscription);

        $previousApp = Schema::getFacadeApplication();
        $isolatedApp = new Container;
        $isolatedApp->instance('db.schema', $schema);
        Schema::clearResolvedInstance('db.schema');
        Schema::setFacadeApplication($isolatedApp);

        try {
            $migration = require __DIR__.'/../../database/migrations/2026_12_05_120000_add_versioned_entitlements_to_central_plans_and_subscriptions.php';
            $migration->up();

            self::assertSame($existingPlan + ['entitlement_template' => null], (array) $connection->table('plans')->first());
            self::assertSame(
                $existingSubscription + ['entitlement_snapshot' => null],
                (array) $connection->table('subscriptions')->first(),
            );

            // Rollback is safe while new columns are empty; export once populated.
            $migration->down();
            self::assertSame($existingPlan, (array) $connection->table('plans')->first());
            self::assertSame($existingSubscription, (array) $connection->table('subscriptions')->first());
        } finally {
            Schema::clearResolvedInstance('db.schema');
            Schema::setFacadeApplication($previousApp);
            $connection->disconnect();
        }
    }
}
