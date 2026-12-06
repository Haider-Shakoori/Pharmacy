<?php

namespace Tests\Unit;

use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\EntitlementResolver;
use App\Services\Subscriptions\HostedCentralRolloutReservation;
use App\Services\Subscriptions\HostedCentralRolloutReservationReceipt;
use App\Services\Subscriptions\HostedCentralWriteHoldRehearsal;
use App\Services\Subscriptions\HostedEntitlementPublication;
use App\Services\Subscriptions\HostedReleasedPolicyAuthority;
use App\Services\Subscriptions\HostedRolloutApproval;
use App\Services\Subscriptions\HostedRolloutApprovalLedger;
use App\Services\Subscriptions\HostedRolloutHoldReadback;
use App\Services\Subscriptions\HostedRolloutHoldReadbackState;
use App\Services\Subscriptions\HostedRolloutPhase;
use App\Services\Subscriptions\HostedRolloutPlanner;
use App\Services\Subscriptions\HostedRolloutStoreObservation;
use App\Services\Subscriptions\HostedTenantFenceReceipt;
use App\Services\Subscriptions\HostedTenantFenceReservation;
use App\Services\Subscriptions\HostedTenantShadowInstaller;
use App\Services\Subscriptions\HostedTenantWriteHoldRehearsal;
use App\Services\Subscriptions\TenantQuotaGuard;
use App\Services\Subscriptions\TenantQuotaResource;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

    public function test_explicit_hold_blocks_only_the_exact_subscription_without_activating_policy(): void
    {
        [$adapter, $manager, $pending, $approval, $shadow, $now, $ledger] = $this->fixture();
        $db = $manager->getConnection('central');
        $other = '01J00000000000000000000007';
        $snapshot = $db->table('subscriptions')->value('entitlement_snapshot');
        $db->table('subscriptions')->insert(['id' => $other, 'business_id' => 1, 'entitlement_snapshot' => $snapshot]);
        $gate = new HostedCentralWriteHoldRehearsal($manager->getDatabaseManager(), $ledger);
        $receipt = $adapter->holdInitial($pending, $approval, $shadow, $now);
        $mutate = fn (Connection $connection): int => $connection->table('subscriptions')->where('id', self::SUBSCRIPTION)->update(['fixture_writes' => 1]);

        self::assertSame(1, $gate->write(self::TENANT, self::SUBSCRIPTION, $mutate));
        $ledger->recordInitial($pending, $approval, '01J00000000000000000000006', $now);
        $gate->hold($pending, $receipt, $now);
        $gate->hold($pending, $receipt, $now);

        try {
            $gate->write(self::TENANT, self::SUBSCRIPTION, fn () => self::fail('A protected callback ran under a hold.'));
            self::fail('A held subscription must not accept protected writes.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('while the rollout is held', $exception->getMessage());
        }

        self::assertSame(1, $gate->write(self::TENANT, $other, fn (Connection $connection): int => $connection->table('subscriptions')->where('id', $other)->update(['fixture_writes' => 2])));
        self::assertSame(1, (int) $db->table('subscriptions')->where('id', self::SUBSCRIPTION)->value('fixture_writes'));
        self::assertSame(1, $db->table(HostedCentralWriteHoldRehearsal::TABLE)->count());
        self::assertSame(0, $db->table('hosted_effective_publication_confirmations')->count());
        self::assertFalse($manager->getConnection('tenant')->getSchemaBuilder()->hasTable(HostedCentralWriteHoldRehearsal::TABLE));
    }

    public function test_hold_requires_ledger_approval_and_rejects_mismatched_or_expired_evidence(): void
    {
        [$adapter, $manager, $pending, $approval, $shadow, $now, $ledger] = $this->fixture();
        $gate = new HostedCentralWriteHoldRehearsal($manager->getDatabaseManager(), $ledger);
        $receipt = $adapter->holdInitial($pending, $approval, $shadow, $now);
        $this->assertHoldRejected($gate, $manager, $pending, $receipt, $now);

        $ledger->recordInitial($pending, $approval, '01J00000000000000000000006', $now);
        $this->assertHoldRejected($gate, $manager, $pending, $receipt, $approval->expiresAt);
        $this->assertHoldRejected($gate, $manager, $pending, new HostedCentralRolloutReservationReceipt(self::PUBLICATION, str_repeat('f', 64), 1), $now);
    }

    public function test_readback_distinguishes_absence_partial_match_and_incorrect_tenant_evidence(): void
    {
        [$adapter, $manager, $pending, $approval, $shadow, $now, $ledger] = $this->fixture();
        $context = $this->createStub(TenantContext::class);
        $context->method('has')->willReturn(true);
        $context->method('id')->willReturn(self::TENANT);
        $readback = new HostedRolloutHoldReadback($manager->getDatabaseManager(), $context);
        $receipt = $adapter->holdInitial($pending, $approval, $shadow, $now);
        $tenantTable = $manager->getConnection('tenant')->table(HostedTenantWriteHoldRehearsal::TABLE);
        $record = [
            'id' => 1, 'tenant_id' => self::TENANT, 'publication_id' => self::PUBLICATION, 'plan_digest' => $approval->planDigest,
        ];

        self::assertSame(HostedRolloutHoldReadbackState::NeitherRecorded, $readback->compare($pending));
        $tenantTable->insert($record);
        self::assertSame(HostedRolloutHoldReadbackState::Conflict, $readback->compare($pending));
        $tenantTable->where('id', 1)->delete();
        $ledger->recordInitial($pending, $approval, '01J00000000000000000000006', $now);
        (new HostedCentralWriteHoldRehearsal($manager->getDatabaseManager(), $ledger))->hold($pending, $receipt, $now);
        self::assertSame(HostedRolloutHoldReadbackState::CentralOnly, $readback->compare($pending));
        $tenantTable->insert($record);
        self::assertSame(HostedRolloutHoldReadbackState::BothRecorded, $readback->compare($pending));
        $tenantTable->where('id', 1)->update(['plan_digest' => str_repeat('f', 64)]);
        self::assertSame(HostedRolloutHoldReadbackState::Conflict, $readback->compare($pending));

        self::assertSame(0, $manager->getConnection('central')->table('hosted_effective_publication_confirmations')->count());
    }

    public function test_readback_refuses_another_tenant_context(): void
    {
        [, $manager, $pending] = $this->fixture();
        $context = $this->createStub(TenantContext::class);
        $context->method('has')->willReturn(true);
        $context->method('id')->willReturn('01J00000000000000000000008');

        $this->expectException(LogicException::class);
        (new HostedRolloutHoldReadback($manager->getDatabaseManager(), $context))->compare($pending);
    }

    public function test_staged_rollout_resumes_and_promotes_only_while_both_fences_are_held(): void
    {
        [$adapter, $manager, $pending, $approval, , $now, $ledger] = $this->fixture();
        $db = $manager->getDatabaseManager();
        $context = $this->createStub(TenantContext::class);
        $context->method('has')->willReturn(true);
        $context->method('id')->willReturn(self::TENANT);
        $central = $manager->getConnection('central');
        $tenant = $manager->getConnection('tenant');
        $centralHold = new HostedCentralWriteHoldRehearsal($db, $ledger);
        $tenantHold = new HostedTenantWriteHoldRehearsal($context, $db);
        $readback = new HostedRolloutHoldReadback($db, $context);
        $authority = new HostedReleasedPolicyAuthority($db, $context, new EntitlementResolver);
        $assertAuthorityHeld = static function () use ($authority): void {
            try {
                $authority->withReleased(self::TENANT, self::SUBSCRIPTION, fn () => self::fail('Unreleased policy must not authorize a callback.'));
                self::fail('A fully released policy is required.');
            } catch (LogicException $exception) {
                self::assertStringContainsString('fully released matching publication', $exception->getMessage());
            }
        };
        $assertAuthorityHeld();
        $tenant->getSchemaBuilder()->create('users', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->boolean('is_active');
        });
        $quota = new TenantQuotaGuard($db, $context);
        $createUser = fn (string $id): string => $tenant->transaction(fn (): string => $quota->create(
            $tenant, TenantQuotaResource::User, true, static function (Connection $connection) use ($id): string {
                $connection->table('users')->insert(['id' => $id, 'is_active' => true]);

                return $id;
            },
        ));
        $assertQuotaHeld = static function () use ($tenant, $createUser): void {
            try {
                $createUser('blocked');
                self::fail('A real quota mutation must not use a partly released or drifted rollout.');
            } catch (LogicException $exception) {
                self::assertStringContainsString('fully released rollout', $exception->getMessage());
            }
            self::assertFalse($tenant->table('users')->where('id', 'blocked')->exists());
        };

        $ledger->recordInitial($pending, $approval, '01J00000000000000000000006', $now);
        $verified = $ledger->findInitial($pending, $now);
        self::assertNotNull($verified);
        (new HostedTenantShadowInstaller($context, $db))->installInitial($pending, $verified, $now);
        $row = $tenant->table('tenant_entitlement_publication_receipts')->where('publication_id', $pending->publicationId)->first();
        self::assertNotNull($row);
        self::assertSame('shadow', $row->observed_state);
        $shadow = new HostedRolloutStoreObservation(HostedRolloutPhase::ShadowInstalled, 0, 0, null, $row->review_digest, hash('sha256', $row->quota_document));

        $centralReservation = $adapter->holdInitial($pending, $verified, $shadow, $now);
        self::assertSame(HostedRolloutHoldReadbackState::NeitherRecorded, $readback->compare($pending));
        $centralHold->hold($pending, $centralReservation, $now);
        self::assertSame(HostedRolloutHoldReadbackState::CentralOnly, $readback->compare($pending));
        $centralEvidence = new HostedRolloutStoreObservation(HostedRolloutPhase::Held, $centralReservation->epoch, 0, null, $centralReservation->publicationDigest);
        $tenantReservation = (new HostedTenantFenceReservation($context, $db))->reserveInitial($pending, $centralEvidence, $shadow, $verified, $now, true);
        $incorrect = new HostedTenantFenceReceipt($tenantReservation->publicationId, 1, $tenantReservation->observedCentralEpoch + 1, $tenantReservation->planDigest);

        try {
            $tenantHold->hold($incorrect, $now);
            self::fail('An incorrect local receipt must not establish a hold.');
        } catch (LogicException) {
            self::assertSame(HostedRolloutHoldReadbackState::CentralOnly, $readback->compare($pending));
        }

        try {
            $tenantHold->promoteInitial($centralHold, $pending, $now);
            self::fail('A reservation without a tenant hold must not promote.');
        } catch (LogicException) {
            self::assertNull($tenant->table('tenant_quota_state')->value('active_quota_policy'));
        }

        $tenantHold->hold($tenantReservation, $now);
        $assertQuotaHeld();
        $assertAuthorityHeld();
        self::assertSame(HostedRolloutHoldReadbackState::BothRecorded, $readback->compare($pending));
        foreach ([
            fn () => $centralHold->write(self::TENANT, self::SUBSCRIPTION, fn () => self::fail('The central callback must not run.')),
            fn () => $tenantHold->write(fn () => self::fail('The tenant callback must not run.')),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('The protected write must be blocked.');
            } catch (LogicException $exception) {
                self::assertStringContainsString('while the rollout is held', $exception->getMessage());
            }
        }

        self::assertSame(0, $central->table('hosted_effective_publication_confirmations')->count());
        self::assertSame('requested', $central->table('hosted_entitlement_publication_candidates')->value('state'));
        self::assertNull($tenant->table('tenant_quota_state')->value('active_quota_policy'));
        $receipts = $tenant->table('tenant_entitlement_publication_receipts');
        self::assertSame('shadow', (clone $receipts)->value('observed_state'));
        foreach ([$verified->expiresAt, $now] as $at) {
            if ($at === $now) {
                $tenant->table('tenant_entitlement_rollout_fences')->update(['quota_digest' => str_repeat('0', 64)]);
            }
            try {
                $tenantHold->promoteInitial($centralHold, $pending, $at);
                self::fail('Expired or altered approval evidence must not promote.');
            } catch (LogicException) {
                self::assertNull($tenant->table('tenant_quota_state')->value('active_quota_policy'));
                self::assertSame('shadow', (clone $receipts)->value('observed_state'));
                self::assertNull((clone $receipts)->value('confirmation_id'));
            }
        }

        $tenant->table('tenant_entitlement_rollout_fences')->update(['quota_digest' => hash('sha256', $pending->tenantQuotaCandidate())]);
        try {
            $tenantHold->confirmInitial($centralHold, $pending, $now);
            self::fail('Central confirmation before tenant promotion must not be recorded.');
        } catch (LogicException) {
            self::assertSame(0, $central->table('hosted_effective_publication_confirmations')->count());
        }

        $confirmation = $tenantHold->promoteInitial($centralHold, $pending, $now);
        self::assertSame(26, strlen($confirmation));
        self::assertSame($confirmation, $tenantHold->promoteInitial($centralHold, $pending, $now));
        self::assertSame('effective', (clone $receipts)->value('observed_state'));
        self::assertSame($confirmation, (clone $receipts)->value('confirmation_id'));
        self::assertSame($pending->tenantQuotaCandidate(), $tenant->table('tenant_quota_state')->value('active_quota_policy'));
        self::assertSame(0, $central->table('hosted_effective_publication_confirmations')->count());
        self::assertSame(HostedRolloutHoldReadbackState::BothRecorded, $readback->compare($pending));
        $confirmations = $central->table('hosted_effective_publication_confirmations');
        self::assertSame($confirmation, $tenantHold->confirmInitial($centralHold, $pending, $now));
        self::assertSame($confirmation, $tenantHold->confirmInitial($centralHold, $pending, $now));
        self::assertSame(1, (clone $confirmations)->count());
        self::assertSame($confirmation, (clone $confirmations)->value('confirmation_id'));
        self::assertSame(HostedRolloutHoldReadbackState::BothRecorded, $readback->compare($pending));
        try {
            $centralHold->write(self::TENANT, self::SUBSCRIPTION, fn () => self::fail('Confirmation did not release the central hold.'));
            self::fail('Confirmation must keep protected central writes held.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('while the rollout is held', $exception->getMessage());
        }

        $receipts->update(['confirmation_id' => '01J00000000000000000000007']);
        try {
            $tenantHold->confirmInitial($centralHold, $pending, $now);
            self::fail('A conflicting held receipt must not replace the confirmation.');
        } catch (LogicException) {
            self::assertSame($confirmation, (clone $confirmations)->value('confirmation_id'));
        }
        try {
            $tenantHold->releaseTenantInitial($centralHold, $pending, $now);
            self::fail('Release cannot use a mismatched tenant confirmation.');
        } catch (LogicException) {
            self::assertNull($tenant->table(HostedTenantWriteHoldRehearsal::TABLE)->value('released_confirmation_id'));
        }

        $receipts->update(['confirmation_id' => $confirmation]);
        try {
            $tenantHold->releaseCentralInitial($centralHold, $pending, $now);
            self::fail('The central hold cannot release ahead of tenant.');
        } catch (LogicException) {
            self::assertNull($central->table(HostedCentralWriteHoldRehearsal::TABLE)->value('released_confirmation_id'));
        }

        $tenant->getSchemaBuilder()->create('rehearsal_writes', function (Blueprint $table): void {
            $table->integer('id')->primary();
        });
        self::assertSame($confirmation, $tenantHold->releaseTenantInitial($centralHold, $pending, $now));
        self::assertSame($confirmation, $tenantHold->releaseTenantInitial($centralHold, $pending, $now));
        $assertQuotaHeld();
        $assertAuthorityHeld();
        self::assertTrue($tenantHold->write(fn (Connection $db): bool => $db->table('rehearsal_writes')->insert(['id' => 1])));
        try {
            $centralHold->write(self::TENANT, self::SUBSCRIPTION, fn () => self::fail('Central still has not recorded release.'));
            self::fail('Central writes must remain held.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('while the rollout is held', $exception->getMessage());
        }

        self::assertSame($confirmation, $tenantHold->releaseCentralInitial($centralHold, $pending, $now));
        self::assertSame($confirmation, $tenantHold->releaseCentralInitial($centralHold, $pending, $now));
        self::assertSame('owner', $createUser('owner'));
        $authorized = $authority->withReleased(self::TENANT, self::SUBSCRIPTION, function (EntitlementPolicy $policy, Connection $connection, int $releasedAt) use ($central, $tenant, $now): array {
            self::assertSame($central, $connection);
            self::assertSame($now->getTimestamp(), $releasedAt);
            self::assertSame(1, $central->transactionLevel());
            self::assertSame(1, $tenant->transactionLevel());

            return $policy->toArray();
        });
        self::assertSame($pending->reviewedPolicy()->toArray(), $authorized);
        $central->table(HostedCentralWriteHoldRehearsal::TABLE)->update(['released_at_epoch' => null]);
        $assertAuthorityHeld();
        $central->table(HostedCentralWriteHoldRehearsal::TABLE)->update(['released_at_epoch' => $now->getTimestamp()]);
        self::assertSame(1, $centralHold->write(self::TENANT, self::SUBSCRIPTION, fn (Connection $db): int => $db
            ->table('subscriptions')->where('id', self::SUBSCRIPTION)->update(['fixture_writes' => 1])));
        self::assertSame(1, $tenant->table('rehearsal_writes')->count());

        $receipts->update(['confirmation_id' => '01J00000000000000000000007']);
        $assertQuotaHeld();
        $assertAuthorityHeld();
        $receipts->update(['confirmation_id' => $confirmation]);
        $confirmations->update(['review_digest' => str_repeat('f', 64)]);
        $assertQuotaHeld();
        $confirmations->update(['review_digest' => $pending->digest]);
        $receipts->update(['confirmation_id' => '01J00000000000000000000007']);
        try {
            $tenantHold->write(fn () => self::fail('A drifted receipt must re-close the tenant guard.'));
            self::fail('Tenant writes must not use a stale release.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('while the rollout is held', $exception->getMessage());
        }
        $confirmations->update(['review_digest' => str_repeat('f', 64)]);
        try {
            $centralHold->write(self::TENANT, self::SUBSCRIPTION, fn () => self::fail('A drifted policy must re-close the central guard.'));
            self::fail('Central writes must not use a stale release.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('while the rollout is held', $exception->getMessage());
        }

        // Loss of the local hold must not silently reclassify an effective receipt as legacy.
        $tenant->table(HostedTenantWriteHoldRehearsal::TABLE)->delete();
        $assertQuotaHeld();
        $assertAuthorityHeld();
        self::assertSame(1, $tenant->table('users')->count());

        self::assertSame(0, $central->transactionLevel());
        self::assertSame(0, $tenant->transactionLevel());
    }

    private function assertHoldRejected(
        HostedCentralWriteHoldRehearsal $gate,
        Manager $manager,
        HostedEntitlementPublication $pending,
        HostedCentralRolloutReservationReceipt $receipt,
        DateTimeImmutable $now,
    ): void {
        try {
            $gate->hold($pending, $receipt, $now);
            self::fail('An unapproved or mismatched hold must not be installed.');
        } catch (LogicException) {
            self::assertSame(0, $manager->getConnection('central')->table(HostedCentralWriteHoldRehearsal::TABLE)->count());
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
            $table->integer('fixture_writes')->default(0);
        });
        $schema->create('hosted_entitlement_publication_candidates', function (Blueprint $table): void {
            $table->string('id')->primary();
            foreach (['tenant_id', 'subscription_id', 'state', 'review_digest', 'approval_reference_id'] as $field) {
                $table->string($field);
            }
            $table->integer('revision');
            $table->integer('prior_active_revision');
            $table->text('pending_policy');
        });
        $schema->create('hosted_central_rollout_reservations', function (Blueprint $table): void {
            $table->string('subscription_id')->primary();
            foreach (['tenant_id', 'publication_id', 'review_digest', 'plan_digest', 'approval_reference_id'] as $field) {
                $table->string($field);
            }
            $table->integer('epoch');
        });
        $prior = Schema::getFacadeApplication();
        $app = new Container;
        $app->instance('db', $manager->getDatabaseManager());
        DB::clearResolvedInstance('db');
        Schema::clearResolvedInstance('db.schema');
        Schema::setFacadeApplication($app);
        try {
            foreach ([
                '2026_12_05_152000_create_hosted_effective_publication_confirmations',
                '2026_12_05_161000_create_hosted_rollout_approvals',
                '2026_12_05_183000_create_hosted_central_rehearsal_holds',
                '2026_12_06_092000_add_release_to_central_rollout_rehearsal',
                '2026_12_06_100000_add_release_time_to_central_rollout',
            ] as $file) {
                $migration = require __DIR__.'/../../database/migrations/'.$file.'.php';
                $migration->up();
            }
            foreach ([
                '2026_12_05_140000_create_tenant_quota_state_table',
                '2026_12_05_152100_create_tenant_entitlement_publication_receipts',
                '2026_12_05_181000_create_tenant_entitlement_rollout_fences',
                '2026_12_05_182000_create_tenant_entitlement_rehearsal_holds',
                '2026_12_06_092000_add_release_to_tenant_rollout_rehearsal',
            ] as $file) {
                $migration = require __DIR__.'/../../database/migrations/tenant/'.$file.'.php';
                $migration->up();
            }
        } finally {
            DB::clearResolvedInstance('db');
            Schema::clearResolvedInstance('db.schema');
            Schema::setFacadeApplication($prior);
        }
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
            'revision' => 1, 'prior_active_revision' => 0, 'pending_policy' => json_encode($policy->toArray(), JSON_THROW_ON_ERROR),
        ]);
        $now = new DateTimeImmutable('2026-12-05T12:00:00Z');
        $approval = new HostedRolloutApproval((new HostedRolloutPlanner($pending, null))->digest(), self::APPROVAL, $now, $now->modify('+1 hour'));
        $shadow = new HostedRolloutStoreObservation(
            HostedRolloutPhase::ShadowInstalled, 0, 0, null, $pending->digest, hash('sha256', $pending->tenantQuotaCandidate()),
        );

        return [new HostedCentralRolloutReservation($manager->getDatabaseManager(), new EntitlementResolver), $manager, $pending, $approval, $shadow, $now, new HostedRolloutApprovalLedger($manager->getDatabaseManager())];
    }
}
