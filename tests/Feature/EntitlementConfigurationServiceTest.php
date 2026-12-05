<?php

namespace Tests\Feature;

use App\Models\EntitlementConfigurationAudit;
use App\Models\Plan;
use App\Models\PlatformAdmin;
use App\Models\Subscription;
use App\Services\Subscriptions\EntitlementConfigurationService;
use App\Services\Subscriptions\EntitlementResolver;
use App\Services\Subscriptions\EntitlementRevisionConflict;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class EntitlementConfigurationServiceTest extends TestCase
{
    private Container $previousContainer;

    private ?ConnectionResolverInterface $previousResolver;

    private mixed $previousFacadeApplication;

    private Connection $central;

    private EntitlementConfigurationService $service;

    private PlatformAdmin $actor;

    private Plan $plan;

    private Subscription $subscription;

    private Subscription $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
        $this->previousResolver = Model::getConnectionResolver();
        $this->previousFacadeApplication = Schema::getFacadeApplication();
        $container = new Container;
        $container->instance('config', new Repository(['tenancy' => ['database' => ['central_connection' => 'central']]]));
        Container::setInstance($container);

        $database = new Manager;
        $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'central');
        // Central models must not use the manager's default connection.
        $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'default');
        Model::setConnectionResolver($database->getDatabaseManager());
        $this->central = $database->getConnection('central');
        $schema = $this->central->getSchemaBuilder();

        $schema->create('plans', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->unsignedInteger('price');
            $table->string('currency');
            $table->json('entitlement_template')->nullable();
        });
        $schema->create('subscriptions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('plan_id');
            $table->string('status');
            $table->string('ends_at');
            $table->json('entitlement_snapshot')->nullable();
        });
        $schema->create('platform_admins', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->boolean('is_active');
        });

        $container->instance('db.schema', $schema);
        Schema::clearResolvedInstance('db.schema');
        Schema::setFacadeApplication($container);
        $migration = require __DIR__.'/../../database/migrations/2026_12_05_130000_create_entitlement_configuration_audits_table.php';
        $migration->up();

        $actorId = (string) Str::ulid();
        $planId = (string) Str::ulid();
        $subId = (string) Str::ulid();
        $otherId = (string) Str::ulid();
        $this->central->table('platform_admins')->insert(['id' => $actorId, 'is_active' => true]);
        $this->central->table('plans')->insert(['id' => $planId, 'price' => 5000, 'currency' => 'AFN']);
        $this->central->table('subscriptions')->insert([
            ['id' => $subId, 'plan_id' => $planId, 'status' => 'active', 'ends_at' => '2027-09-27'],
            ['id' => $otherId, 'plan_id' => $planId, 'status' => 'trial', 'ends_at' => '2026-12-10'],
        ]);
        $this->actor = PlatformAdmin::query()->findOrFail($actorId);
        $this->plan = Plan::query()->findOrFail($planId);
        $this->subscription = Subscription::query()->findOrFail($subId);
        $this->other = Subscription::query()->findOrFail($otherId);
        $this->service = new EntitlementConfigurationService(new EntitlementResolver);
    }

    protected function tearDown(): void
    {
        Schema::clearResolvedInstance('db.schema');
        Schema::setFacadeApplication($this->previousFacadeApplication);
        if ($this->previousResolver === null) {
            Model::unsetConnectionResolver();
        } else {
            Model::setConnectionResolver($this->previousResolver);
        }
        Container::setInstance($this->previousContainer);
        $this->central->disconnect();

        parent::tearDown();
    }

    public function test_previews_and_plan_save_do_not_enroll_or_change_existing_customers(): void
    {
        $preview = $this->service->preview($this->contract());
        self::assertSame(1, $preview->toArray()['entitlement_version']);
        self::assertNull($this->plan->fresh()->getRawOriginal('entitlement_template'));
        self::assertSame(0, EntitlementConfigurationAudit::query()->count());

        $this->service->savePlanTemplate($this->plan, $this->actor, $this->contract(), 0, 'initial_configuration');
        $next = $this->service->previewFromPlan($this->plan, ['max_active_users' => 7]);

        self::assertSame(7, $next->toArray()['max_active_users']);
        self::assertNull($this->subscription->fresh()->getRawOriginal('entitlement_snapshot'));
        self::assertNull($this->other->fresh()->getRawOriginal('entitlement_snapshot'));
        self::assertEquals(5000, $this->plan->fresh()->getRawOriginal('price'));
        self::assertSame('AFN', $this->plan->fresh()->getRawOriginal('currency'));
        self::assertSame(1, EntitlementConfigurationAudit::query()->count());
    }

    public function test_snapshot_requires_opt_in_and_stays_separate_from_later_plan_updates(): void
    {
        $profile = $this->contract();
        try {
            $this->service->saveSubscriptionSnapshot($this->subscription, $this->actor, $profile, 0, 'initial_configuration');
            self::fail('An unconfirmed legacy snapshot was accepted.');
        } catch (InvalidArgumentException) {
            self::assertNull($this->subscription->fresh()->getRawOriginal('entitlement_snapshot'));
            self::assertSame(0, EntitlementConfigurationAudit::query()->count());
        }

        $saved = $this->service->saveSubscriptionSnapshot($this->subscription, $this->actor, $profile, 0, 'initial_configuration', true);
        $this->service->savePlanTemplate($this->plan, $this->actor, array_replace($profile, ['max_active_users' => 9]), 0, 'initial_configuration');

        $actual = json_decode($this->subscription->fresh()->getRawOriginal('entitlement_snapshot'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($saved->toArray(), $actual);
        self::assertSame(5, $actual['max_active_users']);
        self::assertSame('active', $this->subscription->fresh()->getRawOriginal('status'));
        self::assertSame('2027-09-27', $this->subscription->fresh()->getRawOriginal('ends_at'));
        self::assertNull($this->other->fresh()->getRawOriginal('entitlement_snapshot'));
        $audit = EntitlementConfigurationAudit::query()->where('target_type', 'subscription')->firstOrFail();
        self::assertSame($this->actor->getKey(), $audit->platform_admin_id);
        self::assertSame($this->subscription->getKey(), $audit->target_id);
        self::assertSame(0, $audit->previous_revision);
        self::assertSame(1, $audit->new_revision);
        self::assertNull($audit->previous_edition);
        self::assertSame('desktop_only', $audit->new_edition);
        self::assertSame('initial_configuration', $audit->reason);
        self::assertContains('features', $audit->changed_fields);
        self::assertNotContains('reports', $audit->changed_fields);
    }

    public function test_updates_with_current_revision_and_rejects_stale_revision(): void
    {
        $profile = $this->contract();
        $this->service->saveSubscriptionSnapshot($this->subscription, $this->actor, $profile, 0, 'initial_configuration', true);
        $saved = $this->service->saveSubscriptionSnapshot($this->subscription, $this->actor, array_replace($profile, ['max_active_users' => 9]), 1, 'contract_change');
        self::assertSame(2, $saved->toArray()['entitlement_version']);
        self::assertSame(
            ['max_active_users'],
            EntitlementConfigurationAudit::query()->where('new_revision', 2)->firstOrFail()->changed_fields,
        );

        $this->expectException(EntitlementRevisionConflict::class);
        $this->service->saveSubscriptionSnapshot($this->subscription, $this->actor, $profile, 1, 'correction');
    }

    public function test_reductions_rejected_and_unchanged_content_is_a_noop(): void
    {
        $profile = $this->contract();
        $this->service->saveSubscriptionSnapshot($this->subscription, $this->actor, $profile, 0, 'initial_configuration', true);
        $duplicate = $this->service->saveSubscriptionSnapshot($this->subscription, $this->actor, $profile, 1, 'correction');
        self::assertSame(1, $duplicate->toArray()['entitlement_version']);

        foreach ([
            ['max_active_users' => 4],
            ['desktop' => false, 'web' => true, 'edition' => 'custom', 'max_windows_devices' => 0, 'offline_verification_seconds' => 0],
            ['features' => []],
        ] as $downgrade) {
            try {
                $this->service->saveSubscriptionSnapshot($this->subscription, $this->actor, array_replace($profile, $downgrade), 1, 'correction');
                self::fail('A configuration reduction was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('downgrade', $exception->getMessage());
            }
        }

        self::assertSame(1, EntitlementConfigurationAudit::query()->count());
        self::assertSame(5, json_decode($this->subscription->fresh()->getRawOriginal('entitlement_snapshot'), true, flags: JSON_THROW_ON_ERROR)['max_active_users']);
    }

    public function test_inactive_actor_is_rechecked_from_central_database(): void
    {
        $this->central->table('platform_admins')->where('id', $this->actor->getKey())->update(['is_active' => false]);

        try {
            $this->service->savePlanTemplate($this->plan, $this->actor, $this->contract(), 0, 'initial_configuration');
            self::fail('A disabled admin was permitted to save.');
        } catch (AuthorizationException) {
            self::assertNull($this->plan->fresh()->getRawOriginal('entitlement_template'));
            self::assertSame(0, EntitlementConfigurationAudit::query()->count());
        }
    }

    public function test_audit_failure_rolls_back_snapshot_write(): void
    {
        $this->central->statement("CREATE TRIGGER test_reject_entitlement_audit BEFORE INSERT ON entitlement_configuration_audits BEGIN SELECT RAISE(ABORT, 'test failure'); END");

        try {
            $this->service->saveSubscriptionSnapshot($this->subscription, $this->actor, $this->contract(), 0, 'initial_configuration', true);
            self::fail('Audit insert should have failed.');
        } catch (QueryException) {
            self::assertNull($this->subscription->fresh()->getRawOriginal('entitlement_snapshot'));
            self::assertSame(0, EntitlementConfigurationAudit::query()->count());
        }
    }

    private function contract(): array
    {
        return [
            'edition' => 'desktop_only',
            'web' => false,
            'desktop' => true,
            'mobile' => false,
            'desktop_cloud_sync' => false,
            'max_active_users' => 5,
            'max_branches' => 0,
            'max_windows_devices' => 1,
            'max_lan_terminals' => 0,
            'max_android_devices' => 0,
            'max_ios_devices' => 0,
            'offline_verification_seconds' => 86400,
            'features' => ['reports'],
        ];
    }
}
