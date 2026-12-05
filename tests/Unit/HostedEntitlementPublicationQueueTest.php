<?php

namespace Tests\Unit;

use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\EntitlementPublicationState;
use App\Services\Subscriptions\EntitlementResolver;
use App\Services\Subscriptions\HostedEntitlementPublication;
use App\Services\Subscriptions\HostedEntitlementPublicationQueue;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class HostedEntitlementPublicationQueueTest extends TestCase
{
    private const PUBLICATION = '01J00000000000000000000001';

    private const TENANT = '01J00000000000000000000002';

    private const SUBSCRIPTION = '01J00000000000000000000003';

    private const BUSINESS = '01J00000000000000000000004';

    private const APPROVAL = '01J00000000000000000000005';

    private const SECOND = '01J00000000000000000000006';

    private const TABLE = 'hosted_entitlement_publication_candidates';

    private mixed $priorFacade;

    private mixed $priorResolver;

    private Connection $central;

    private Connection $tenant;

    private HostedEntitlementPublicationQueue $queue;

    protected function setUp(): void
    {
        parent::setUp();

        $manager = new Manager;
        $manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'central');
        $manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'tenant');
        $db = $manager->getDatabaseManager();
        $db->setDefaultConnection('tenant');
        $this->priorFacade = Schema::getFacadeApplication();
        $this->priorResolver = Model::getConnectionResolver();
        $app = new Container;
        $app->instance('db', $db);
        Schema::clearResolvedInstance('db.schema');
        Schema::setFacadeApplication($app);
        Model::setConnectionResolver($db);

        $this->central = $manager->getConnection('central');
        $this->tenant = $manager->getConnection('tenant');

        $builder = $this->central->getSchemaBuilder();
        $builder->create('businesses', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('tenant_id')->unique();
        });
        $builder->create('subscriptions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('business_id')->unique();
            $table->json('entitlement_snapshot')->nullable();
        });
        $this->central->table('businesses')->insert(['id' => self::BUSINESS, 'tenant_id' => self::TENANT]);
        $this->central->table('subscriptions')->insert([
            'id' => self::SUBSCRIPTION,
            'business_id' => self::BUSINESS,
            'entitlement_snapshot' => json_encode($this->policy()->toArray(), JSON_THROW_ON_ERROR),
        ]);
        $this->migration()->up();
        $this->queue = new HostedEntitlementPublicationQueue(new EntitlementResolver);
    }

    protected function tearDown(): void
    {
        Schema::clearResolvedInstance('db.schema');
        Schema::setFacadeApplication($this->priorFacade);
        if ($this->priorResolver === null) {
            Model::unsetConnectionResolver();
        } else {
            Model::setConnectionResolver($this->priorResolver);
        }
        $this->central->disconnect();
        $this->tenant->disconnect();

        parent::tearDown();
    }

    public function test_identical_request_only_creates_one_pending_row_on_the_central_connection(): void
    {
        $requested = $this->request();
        $first = $this->queue->append($requested, self::APPROVAL);
        $repeat = $this->queue->append($requested, self::APPROVAL);

        self::assertSame(self::PUBLICATION, $repeat->getKey());
        self::assertSame($first->getRawOriginal('requested_at'), $repeat->getRawOriginal('requested_at'));
        self::assertSame(EntitlementPublicationState::Requested, $first->state);
        self::assertSame($requested->digest, $first->review_digest);
        self::assertSame($this->policy()->toArray(), $first->pending_policy);
        self::assertSame(1, $this->central->table(self::TABLE)->count());
        self::assertFalse($this->tenant->getSchemaBuilder()->hasTable(self::TABLE));
    }

    public function test_conflicting_approval_reference_is_not_an_idempotent_repeat(): void
    {
        $this->queue->append($this->request(), self::APPROVAL);

        $this->expectException(InvalidArgumentException::class);
        $this->queue->append($this->request(), self::SECOND);
    }

    public function test_stale_review_cannot_reserve_after_central_edit(): void
    {
        $first = $this->request();
        $this->central->table('subscriptions')->where('id', self::SUBSCRIPTION)
            ->update(['entitlement_snapshot' => json_encode($this->policy(revision: 3)->toArray(), JSON_THROW_ON_ERROR)]);

        try {
            $this->queue->append($first, self::APPROVAL);
            self::fail('A previously reviewed contract cannot supersede a changed staged revision.');
        } catch (InvalidArgumentException) {
            self::assertSame(0, $this->central->table(self::TABLE)->count());
        }
    }

    public function test_tenant_scope_must_match_persisted_subject(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->queue->append($this->request(tenant: self::SECOND), self::APPROVAL);
    }

    public function test_different_initial_id_cannot_reserve_an_existing_pending_subject(): void
    {
        $this->queue->append($this->request(), self::APPROVAL);

        $this->expectException(InvalidArgumentException::class);
        $this->queue->append($this->request(id: self::SECOND), self::APPROVAL);
    }

    public function test_inconsistent_stored_policy_is_never_reused(): void
    {
        $this->queue->append($this->request(), self::APPROVAL);
        $this->central->table(self::TABLE)->where('id', self::PUBLICATION)->update([
            'pending_policy' => json_encode($this->policy(users: 6)->toArray(), JSON_THROW_ON_ERROR),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->queue->append($this->request(), self::APPROVAL);
    }

    public function test_repo_cannot_write_non_requested_state_or_replace_active_revision(): void
    {
        $requested = $this->request();
        $installed = $requested->acknowledgeTenantInstallation(
            self::PUBLICATION, self::TENANT, self::SUBSCRIPTION, 2, $requested->digest, $requested->tenantQuotaCandidate(),
        );

        foreach ([$installed, $this->request(prior: 1)] as $candidate) {
            try {
                $this->queue->append($candidate, self::APPROVAL);
                self::fail('Only first requested candidate rows can be persisted.');
            } catch (InvalidArgumentException) {
                self::assertSame(0, $this->central->table(self::TABLE)->count());
            }
        }
    }

    public function test_populated_queue_is_not_dropped_by_rollback(): void
    {
        $this->queue->append($this->request(), self::APPROVAL);

        try {
            $this->migration()->down();
            self::fail('Rollback must retain publication history.');
        } catch (LogicException) {
            self::assertSame(1, $this->central->table(self::TABLE)->count());
        }
    }

    private function migration(): object
    {
        return require __DIR__.'/../../database/migrations/2026_12_05_151000_create_hosted_entitlement_publication_candidates.php';
    }

    private function request(string $id = self::PUBLICATION, string $tenant = self::TENANT, int $prior = 0): HostedEntitlementPublication
    {
        $staged = $this->policy();
        $digest = HostedEntitlementPublication::reviewDigest($id, $tenant, self::SUBSCRIPTION, $prior, $staged);

        return HostedEntitlementPublication::request($id, $tenant, self::SUBSCRIPTION, $prior, $staged, $digest);
    }

    private function policy(int $revision = 2, int $users = 5): EntitlementPolicy
    {
        return EntitlementPolicy::fromArray([
            'schema_version' => 1,
            'entitlement_version' => $revision,
            'edition' => 'web_only',
            'web' => true,
            'desktop' => false,
            'mobile' => false,
            'desktop_cloud_sync' => false,
            'max_active_users' => $users,
            'max_branches' => 2,
            'max_windows_devices' => 0,
            'max_lan_terminals' => 0,
            'max_android_devices' => 0,
            'max_ios_devices' => 0,
            'offline_verification_seconds' => 0,
            'features' => [],
        ]);
    }
}
