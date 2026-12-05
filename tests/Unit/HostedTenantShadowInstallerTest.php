<?php

namespace Tests\Unit;

use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\EntitlementPublicationState;
use App\Services\Subscriptions\HostedEntitlementPublication;
use App\Services\Subscriptions\HostedRolloutApproval;
use App\Services\Subscriptions\HostedRolloutPlanner;
use App\Services\Subscriptions\HostedTenantShadowInstaller;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use LogicException;
use PHPUnit\Framework\TestCase;

final class HostedTenantShadowInstallerTest extends TestCase
{
    private const TENANT = '01J00000000000000000000001';

    private const SUBSCRIPTION = '01J00000000000000000000002';

    private const PUBLICATION = '01J00000000000000000000003';

    private const APPROVAL = '01J00000000000000000000004';

    public function test_exact_approved_shadow_is_idempotent_and_never_effective(): void
    {
        [$installer, $database, $publication, $approval, $now] = $this->fixture();
        $tenant = $database->getConnection('tenant');
        $central = $database->getConnection('central');

        $first = $installer->installInitial($publication, $approval, $now);
        $retry = $installer->installInitial($publication, $approval, $now);

        self::assertSame(EntitlementPublicationState::TenantInstalled, $first->state);
        self::assertSame($first->digest, $retry->digest);
        self::assertNull($retry->activePolicy());
        self::assertNull($tenant->table('tenant_quota_state')->value('active_quota_policy'));
        $records = $tenant->table('tenant_entitlement_publication_receipts');
        self::assertSame(1, $records->count());
        self::assertSame('shadow', $records->value('observed_state'));
        self::assertNull($records->value('confirmation_id'));
        self::assertFalse($central->getSchemaBuilder()->hasTable('tenant_entitlement_publication_receipts'));
    }

    public function test_expired_approval_has_no_side_effect_at_boundary(): void
    {
        [$installer, $database, $publication, $approval] = $this->fixture();
        try {
            $installer->installInitial($publication, $approval, $approval->expiresAt);
            self::fail('Expired approval must not install a shadow.');
        } catch (LogicException) {
            self::assertSame(0, $database->getConnection('tenant')->table('tenant_entitlement_publication_receipts')->count());
        }
    }

    public function test_conflicting_receipt_is_preserved(): void
    {
        [$installer, $database, $publication, $approval, $now] = $this->fixture();
        $installer->installInitial($publication, $approval, $now);
        $receipts = $database->getConnection('tenant')->table('tenant_entitlement_publication_receipts');
        $receipts->update(['confirmation_id' => self::APPROVAL]);
        try {
            $installer->installInitial($publication, $approval, $now);
            self::fail('Conflicting receipts must not be overwritten.');
        } catch (LogicException) {
            self::assertSame(self::APPROVAL, $receipts->value('confirmation_id'));
        }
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

        return [new HostedTenantShadowInstaller($context, $database->getDatabaseManager()), $database, $publication, $approval, $now];
    }
}
