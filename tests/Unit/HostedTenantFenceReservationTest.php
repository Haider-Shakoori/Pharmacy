<?php

namespace Tests\Unit;

use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\HostedEntitlementPublication;
use App\Services\Subscriptions\HostedRolloutApproval;
use App\Services\Subscriptions\HostedRolloutPhase;
use App\Services\Subscriptions\HostedRolloutPlanner;
use App\Services\Subscriptions\HostedRolloutStoreObservation;
use App\Services\Subscriptions\HostedTenantFenceReservation;
use App\Services\Subscriptions\HostedTenantShadowInstaller;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\TestCase;

final class HostedTenantFenceReservationTest extends TestCase
{
    private const TENANT = '01J00000000000000000000001';

    private const SUBSCRIPTION = '01J00000000000000000000002';

    private const PUBLICATION = '01J00000000000000000000003';

    private const APPROVAL = '01J00000000000000000000004';

    public function test_initial_shadow_reserves_once_without_activating_any_quota(): void
    {
        [$service, $database, $publication, $central, $tenant, $approval, $now] = $this->fixture();

        $first = $service->reserveInitial($publication, $central, $tenant, $approval, $now, true);
        $retry = $service->reserveInitial($publication, $central, $tenant, $approval, $now, true);

        self::assertSame($publication->publicationId, $first->publicationId);
        self::assertSame(1, $first->reservedEpoch);
        self::assertSame($central->epoch, $first->observedCentralEpoch);
        self::assertEquals($first, $retry);
        $db = $database->getConnection('tenant');
        self::assertSame(1, $db->table('tenant_entitlement_rollout_fences')->count());
        self::assertNull($db->table('tenant_quota_state')->value('active_quota_policy'));
        self::assertSame('shadow', $db->table('tenant_entitlement_publication_receipts')->value('observed_state'));
        self::assertFalse($database->getConnection('central')->getSchemaBuilder()->hasTable('tenant_entitlement_rollout_fences'));
    }

    public function test_approval_expiry_at_exact_boundary_does_not_reserve(): void
    {
        [$service, $database, $publication, $central, $tenant, $approval] = $this->fixture();
        try {
            $service->reserveInitial($publication, $central, $tenant, $approval, $approval->expiresAt, true);
            self::fail('An expired rollout approval must not reserve a fence.');
        } catch (LogicException) {
            self::assertSame(0, $database->getConnection('tenant')->table('tenant_entitlement_rollout_fences')->count());
        }
    }

    public function test_changed_central_epoch_does_not_overwrite_previous_reservation(): void
    {
        [$service, $database, $publication, $central, $tenant, $approval, $now] = $this->fixture();
        $service->reserveInitial($publication, $central, $tenant, $approval, $now, true);
        $different = new HostedRolloutStoreObservation(HostedRolloutPhase::Held, 2, 0, null, $publication->digest);

        try {
            $service->reserveInitial($publication, $different, $tenant, $approval, $now, true);
            self::fail('A conflicting observation must not overwrite the reservation.');
        } catch (LogicException) {
            self::assertSame(1, $database->getConnection('tenant')->table('tenant_entitlement_rollout_fences')->value('central_epoch'));
        }
    }

    public function test_missing_shadow_cannot_reserve(): void
    {
        [$service, $database, $publication, $central, $tenant, $approval, $now] = $this->fixture();
        $database->getConnection('tenant')->table('tenant_entitlement_publication_receipts')->delete();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The local initial shadow is missing or conflicts.');
        $service->reserveInitial($publication, $central, $tenant, $approval, $now, true);
    }

    private function fixture(): array
    {
        $database = new Manager;
        $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'central');
        $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'tenant');
        $tenant = $database->getConnection('tenant');
        $tenant->getSchemaBuilder()->create('tenant_quota_state', function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->text('active_quota_policy')->nullable();
        });
        $tenant->table('tenant_quota_state')->insert(['id' => 1, 'active_quota_policy' => null]);
        $tenant->getSchemaBuilder()->create('tenant_entitlement_publication_receipts', function (Blueprint $table): void {
            $table->string('publication_id')->primary();
            $table->string('tenant_id');
            $table->string('subscription_id');
            $table->integer('revision');
            $table->string('review_digest');
            $table->string('observed_state');
            $table->string('confirmation_id')->nullable();
            $table->text('quota_document');
        });
        $context = $this->createStub(TenantContext::class);
        $context->method('has')->willReturn(true);
        $context->method('id')->willReturn(self::TENANT);
        $policy = EntitlementPolicy::fromArray([
            'schema_version' => 1, 'entitlement_version' => 1, 'edition' => 'web_only',
            'web' => true, 'desktop' => false, 'mobile' => false, 'desktop_cloud_sync' => false,
            'max_active_users' => 2, 'max_branches' => 1, 'max_windows_devices' => 0,
            'max_lan_terminals' => 0, 'max_android_devices' => 0, 'max_ios_devices' => 0,
            'offline_verification_seconds' => 0, 'features' => [],
        ]);
        $digest = HostedEntitlementPublication::reviewDigest(self::PUBLICATION, self::TENANT, self::SUBSCRIPTION, 0, $policy);
        $publication = HostedEntitlementPublication::request(self::PUBLICATION, self::TENANT, self::SUBSCRIPTION, 0, $policy, $digest);
        $now = new DateTimeImmutable('2026-12-05T12:00:00Z');
        $approval = new HostedRolloutApproval((new HostedRolloutPlanner($publication, null))->digest(), self::APPROVAL, $now, $now->modify('+1 hour'));

        $manager = $database->getDatabaseManager();
        $priorApp = Schema::getFacadeApplication();
        $app = new Container;
        $app->instance('db', $manager);
        Schema::clearResolvedInstance('db.schema');
        Schema::setFacadeApplication($app);
        try {
            $migration = require __DIR__.'/../../database/migrations/tenant/2026_12_05_181000_create_tenant_entitlement_rollout_fences.php';
            $migration->up();
        } finally {
            Schema::clearResolvedInstance('db.schema');
            Schema::setFacadeApplication($priorApp);
        }

        (new HostedTenantShadowInstaller($context, $manager))->installInitial($publication, $approval, $now);
        $central = new HostedRolloutStoreObservation(HostedRolloutPhase::Held, 1, 0, null, $publication->digest);
        $tenantEvidence = new HostedRolloutStoreObservation(
            HostedRolloutPhase::ShadowInstalled, 0, 0, null, $publication->digest, hash('sha256', $publication->tenantQuotaCandidate()),
        );

        return [new HostedTenantFenceReservation($context, $manager), $database, $publication, $central, $tenantEvidence, $approval, $now];
    }
}
