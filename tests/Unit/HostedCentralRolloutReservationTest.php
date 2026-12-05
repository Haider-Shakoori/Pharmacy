<?php

namespace Tests\Unit;

use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\EntitlementResolver;
use App\Services\Subscriptions\HostedCentralRolloutReservation;
use App\Services\Subscriptions\HostedEntitlementPublication;
use App\Services\Subscriptions\HostedRolloutApproval;
use App\Services\Subscriptions\HostedRolloutPhase;
use App\Services\Subscriptions\HostedRolloutPlanner;
use App\Services\Subscriptions\HostedRolloutStoreObservation;
use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use LogicException;
use PHPUnit\Framework\TestCase;

final class HostedCentralRolloutReservationTest extends TestCase
{
    private const TENANT = '01J00000000000000000000001';

    private const SUBSCRIPTION = '01J00000000000000000000002';

    private const PUBLICATION = '01J00000000000000000000003';

    private const APPROVAL = '01J00000000000000000000004';

    public function test_reservation_is_idempotent_but_does_not_confirm_a_publication(): void
    {
        [$adapter, $manager, $pending, $approval, $shadow, $now] = $this->fixture();
        $first = $adapter->holdInitial($pending, $approval, $shadow, $now);
        $again = $adapter->holdInitial($pending, $approval, $shadow, $now);
        self::assertSame($pending->publicationId, $first->publicationId);
        self::assertSame($first->epoch, $again->epoch);
        self::assertSame($pending->digest, $again->publicationDigest);
        $central = $manager->getConnection('central');
        self::assertSame(1, $central->table('hosted_central_rollout_reservations')->count());
        self::assertSame(0, $central->table('hosted_effective_publication_confirmations')->count());
        self::assertFalse($manager->getConnection('tenant')->getSchemaBuilder()->hasTable('hosted_central_rollout_reservations'));
    }

    public function test_conflicting_candidate_is_not_overwritten(): void
    {
        [$adapter, $manager, $pending, $approval, $shadow, $now] = $this->fixture();
        $central = $manager->getConnection('central');
        $central->table('hosted_entitlement_publication_candidates')->update(['state' => 'failed']);
        try {
            $adapter->holdInitial($pending, $approval, $shadow, $now);
            self::fail('A failed candidate cannot reserve the rollout.');
        } catch (LogicException) {
            self::assertSame(0, $central->table('hosted_central_rollout_reservations')->count());
            self::assertSame('failed', $central->table('hosted_entitlement_publication_candidates')->value('state'));
        }
    }

    public function test_expired_approval_leaves_no_reservation(): void
    {
        [$adapter, $manager, $pending, $approval, $shadow] = $this->fixture();
        try {
            $adapter->holdInitial($pending, $approval, $shadow, $approval->expiresAt);
            self::fail('An expired approval cannot reserve the rollout.');
        } catch (LogicException) {
            self::assertSame(0, $manager->getConnection('central')->table('hosted_central_rollout_reservations')->count());
        }
    }

    private function fixture(): array
    {
        $manager = new Manager;
        $manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'central');
        $manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'tenant');
        $central = $manager->getConnection('central');
        $schema = $central->getSchemaBuilder();
        $schema->create('businesses', function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->string('tenant_id');
        });
        $schema->create('subscriptions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->integer('business_id');
            $table->text('entitlement_snapshot');
        });
        $schema->create('hosted_entitlement_publication_candidates', function (Blueprint $table): void {
            $table->string('id')->primary();
            foreach (['tenant_id', 'subscription_id', 'state', 'review_digest', 'approval_reference_id'] as $field) {
                $table->string($field);
            }
            $table->integer('revision');
            $table->integer('prior_active_revision');
        });
        $schema->create('hosted_effective_publication_confirmations', function (Blueprint $table): void {
            $table->string('subscription_id')->primary();
        });
        $schema->create('hosted_central_rollout_reservations', function (Blueprint $table): void {
            $table->string('subscription_id')->primary();
            foreach (['tenant_id', 'publication_id', 'review_digest', 'plan_digest', 'approval_reference_id'] as $field) {
                $table->string($field);
            }
            $table->integer('epoch');
        });
        $policy = EntitlementPolicy::fromArray([
            'schema_version' => 1, 'entitlement_version' => 1, 'edition' => 'web_only',
            'web' => true, 'desktop' => false, 'mobile' => false, 'desktop_cloud_sync' => false,
            'max_active_users' => 2, 'max_branches' => 1, 'max_windows_devices' => 0,
            'max_lan_terminals' => 0, 'max_android_devices' => 0, 'max_ios_devices' => 0,
            'offline_verification_seconds' => 0, 'features' => [],
        ]);
        $digest = HostedEntitlementPublication::reviewDigest(self::PUBLICATION, self::TENANT, self::SUBSCRIPTION, 0, $policy);
        $pending = HostedEntitlementPublication::request(self::PUBLICATION, self::TENANT, self::SUBSCRIPTION, 0, $policy, $digest);
        $central->table('businesses')->insert(['id' => 1, 'tenant_id' => self::TENANT]);
        $central->table('subscriptions')->insert([
            'id' => self::SUBSCRIPTION, 'business_id' => 1, 'entitlement_snapshot' => json_encode($policy->toArray(), JSON_THROW_ON_ERROR),
        ]);
        $central->table('hosted_entitlement_publication_candidates')->insert([
            'id' => self::PUBLICATION, 'tenant_id' => self::TENANT, 'subscription_id' => self::SUBSCRIPTION,
            'state' => 'requested', 'review_digest' => $digest, 'approval_reference_id' => self::APPROVAL,
            'revision' => 1, 'prior_active_revision' => 0,
        ]);
        $now = new DateTimeImmutable('2026-12-05T12:00:00Z');
        $approval = new HostedRolloutApproval((new HostedRolloutPlanner($pending, null))->digest(), self::APPROVAL, $now, $now->modify('+1 hour'));
        $shadow = new HostedRolloutStoreObservation(
            HostedRolloutPhase::ShadowInstalled, 0, 0, null, $pending->digest, hash('sha256', $pending->tenantQuotaCandidate()),
        );

        return [new HostedCentralRolloutReservation($manager->getDatabaseManager(), new EntitlementResolver), $manager, $pending, $approval, $shadow, $now];
    }
}
