<?php

namespace Tests\Unit;

use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\EntitlementResolver;
use App\Services\Subscriptions\HostedActivePublicationResolver;
use App\Services\Subscriptions\HostedEntitlementPublication;
use App\Services\Subscriptions\HostedPublicationObservationStatus;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class HostedActivePublicationResolverTest extends TestCase
{
    private const PUBLICATION = '01J00000000000000000000001';

    private const TENANT = '01J00000000000000000000002';

    private const SUBSCRIPTION = '01J00000000000000000000003';

    private const CONFIRMATION = '01J00000000000000000000004';

    private const CENTRAL_TABLE = 'hosted_effective_publication_confirmations';

    private const TENANT_TABLE = 'tenant_entitlement_publication_receipts';

    private mixed $priorFacade;

    private Connection $central;

    private Connection $tenant;

    private HostedActivePublicationResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $manager = new Manager;
        $manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'central');
        $manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'tenant');
        $db = $manager->getDatabaseManager();
        $db->setDefaultConnection('tenant');
        $this->priorFacade = Schema::getFacadeApplication();
        $app = new Container;
        $app->instance('db', $db);
        Schema::clearResolvedInstance('db.schema');
        Schema::setFacadeApplication($app);

        $this->central = $manager->getConnection('central');
        $this->tenant = $manager->getConnection('tenant');
        $this->resolver = new HostedActivePublicationResolver(new EntitlementResolver);

        (require __DIR__.'/../../database/migrations/2026_12_05_152000_create_hosted_effective_publication_confirmations.php')->up();
        (require __DIR__.'/../../database/migrations/tenant/2026_12_05_152100_create_tenant_entitlement_publication_receipts.php')->up();
        $this->tenant->getSchemaBuilder()->create('tenant_quota_state', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->json('active_quota_policy')->nullable();
        });
        $this->tenant->table('tenant_quota_state')->insert(['id' => 1, 'active_quota_policy' => null]);
    }

    protected function tearDown(): void
    {
        Schema::clearResolvedInstance('db.schema');
        Schema::setFacadeApplication($this->priorFacade);
        $this->central->disconnect();
        $this->tenant->disconnect();

        parent::tearDown();
    }

    public function test_missing_confirmation_does_not_read_staged_state_or_claim_legacy(): void
    {
        $result = $this->resolver->observe($this->central, $this->tenant, self::TENANT, self::SUBSCRIPTION);
        self::assertSame(HostedPublicationObservationStatus::NoConfirmedPublication, $result->status);
        self::assertNull($result->policy);
        self::assertFalse($this->tenant->getSchemaBuilder()->hasTable(self::CENTRAL_TABLE));
        self::assertFalse($this->central->getSchemaBuilder()->hasTable(self::TENANT_TABLE));
    }

    public function test_shadow_never_corroborates_even_if_matching_bytes_are_stored(): void
    {
        $this->createRecords('shadow');
        $result = $this->resolver->observe($this->central, $this->tenant, self::TENANT, self::SUBSCRIPTION);

        self::assertSame(HostedPublicationObservationStatus::AwaitingCorroboration, $result->status);
        self::assertNull($result->policy);
    }

    public function test_central_and_tenant_effective_confirmation_corroborate_only_current_quota(): void
    {
        $publication = $this->createRecords('effective');
        $result = $this->resolver->observe($this->central, $this->tenant, self::TENANT, self::SUBSCRIPTION);

        self::assertSame(HostedPublicationObservationStatus::ConfirmedObservation, $result->status);
        self::assertSame($publication->digest, $result->digest);
        self::assertSame(2, $result->revision);
        self::assertSame($this->policy()->toArray(), $result->policy->toArray());

        $this->tenant->table('tenant_quota_state')->update(['active_quota_policy' => null]);
        $expiredObservation = $this->resolver->observe($this->central, $this->tenant, self::TENANT, self::SUBSCRIPTION);
        self::assertSame(HostedPublicationObservationStatus::AwaitingCorroboration, $expiredObservation->status);
        self::assertNull($expiredObservation->policy);
    }

    public function test_mismatching_confirmation_id_does_not_corroborate(): void
    {
        $this->createRecords('effective');
        $this->tenant->table(self::TENANT_TABLE)->update(['confirmation_id' => self::PUBLICATION]);

        $result = $this->resolver->observe($this->central, $this->tenant, self::TENANT, self::SUBSCRIPTION);
        self::assertSame(HostedPublicationObservationStatus::AwaitingCorroboration, $result->status);
        self::assertNull($result->policy);
    }

    public function test_central_subject_mismatch_fails_closed(): void
    {
        $this->createRecords('effective');

        $this->expectException(InvalidArgumentException::class);
        $this->resolver->observe($this->central, $this->tenant, self::PUBLICATION, self::SUBSCRIPTION);
    }

    public function test_swapped_database_scopes_fail_closed(): void
    {
        $this->expectException(LogicException::class);
        $this->resolver->observe($this->tenant, $this->central, self::TENANT, self::SUBSCRIPTION);
    }

    private function createRecords(string $observedState): HostedEntitlementPublication
    {
        $policy = $this->policy();
        $digest = HostedEntitlementPublication::reviewDigest(self::PUBLICATION, self::TENANT, self::SUBSCRIPTION, 0, $policy);
        $publication = HostedEntitlementPublication::request(self::PUBLICATION, self::TENANT, self::SUBSCRIPTION, 0, $policy, $digest);
        $identity = [
            'publication_id' => self::PUBLICATION,
            'tenant_id' => self::TENANT,
            'subscription_id' => self::SUBSCRIPTION,
            'revision' => 2,
            'review_digest' => $digest,
        ];
        $this->central->table(self::CENTRAL_TABLE)->insert($identity + [
            'prior_active_revision' => 0,
            'confirmation_id' => self::CONFIRMATION,
            'effective_policy' => json_encode($policy->toArray(), JSON_THROW_ON_ERROR),
        ]);
        $this->tenant->table(self::TENANT_TABLE)->insert($identity + [
            'observed_state' => $observedState,
            'confirmation_id' => $observedState === 'effective' ? self::CONFIRMATION : null,
            'quota_document' => $publication->tenantQuotaCandidate(),
        ]);
        $this->tenant->table('tenant_quota_state')->update(['active_quota_policy' => $publication->tenantQuotaCandidate()]);

        return $publication;
    }

    private function policy(): EntitlementPolicy
    {
        return EntitlementPolicy::fromArray([
            'schema_version' => 1,
            'entitlement_version' => 2,
            'edition' => 'web_only',
            'web' => true,
            'desktop' => false,
            'mobile' => false,
            'desktop_cloud_sync' => false,
            'max_active_users' => 5,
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
