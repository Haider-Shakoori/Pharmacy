<?php

namespace Tests\Unit;

use App\Models\PlatformAdmin;
use App\Models\User;
use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\HostedEntitlementPublication;
use App\Services\Subscriptions\HostedRolloutApproval;
use App\Services\Subscriptions\HostedRolloutApprovalIssuer;
use App\Services\Subscriptions\HostedRolloutApprovalLedger;
use App\Services\Subscriptions\HostedRolloutPlanner;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Gate;
use Illuminate\Auth\SessionGuard;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class HostedRolloutApprovalLedgerTest extends TestCase
{
    private const TENANT = '01J00000000000000000000001';

    private const BUSINESS = '01J00000000000000000000002';

    private const SUBSCRIPTION = '01J00000000000000000000003';

    private const PUBLICATION = '01J00000000000000000000004';

    private const APPROVAL = '01J00000000000000000000005';

    private const AUTHORITY = '01J00000000000000000000006';

    private Connection $central;

    private Connection $tenant;

    private DateTimeImmutable $now;

    private HostedEntitlementPublication $publication;

    private HostedRolloutApproval $approval;

    private HostedRolloutApprovalLedger $ledger;

    protected function setUp(): void
    {
        parent::setUp();

        $manager = new Manager;
        foreach (['central', 'tenant'] as $name) {
            $manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], $name);
        }
        $db = $manager->getDatabaseManager();
        $db->setDefaultConnection('tenant');
        $this->central = $db->connection('central');
        $this->tenant = $db->connection('tenant');
        $this->ledger = new HostedRolloutApprovalLedger($db);
        $this->now = new DateTimeImmutable('2026-12-05T12:00:00Z');
        $policy = EntitlementPolicy::fromArray([
            'schema_version' => 1, 'entitlement_version' => 1, 'edition' => 'web_only',
            'web' => true, 'desktop' => false, 'mobile' => false, 'desktop_cloud_sync' => false,
            'max_active_users' => 2, 'max_branches' => 1, 'max_windows_devices' => 0,
            'max_lan_terminals' => 0, 'max_android_devices' => 0, 'max_ios_devices' => 0,
            'offline_verification_seconds' => 0, 'features' => [],
        ]);
        $digest = HostedEntitlementPublication::reviewDigest(self::PUBLICATION, self::TENANT, self::SUBSCRIPTION, 0, $policy);
        $this->publication = HostedEntitlementPublication::request(self::PUBLICATION, self::TENANT, self::SUBSCRIPTION, 0, $policy, $digest);
        $this->approval = new HostedRolloutApproval(
            (new HostedRolloutPlanner($this->publication, null))->digest(), self::APPROVAL, $this->now, $this->now->modify('+1 hour'),
        );

        $prior = Schema::getFacadeApplication();
        $app = new Container;
        $app->instance('db', $db);
        Schema::setFacadeApplication($app);
        try {
            foreach ([
                '2026_12_05_151000_create_hosted_entitlement_publication_candidates',
                '2026_12_05_152000_create_hosted_effective_publication_confirmations',
                '2026_12_05_161000_create_hosted_rollout_approvals',
            ] as $file) {
                $migration = require __DIR__.'/../../database/migrations/'.$file.'.php';
                $migration->up();
            }
        } finally {
            Schema::setFacadeApplication($prior);
        }

        $schema = $this->central->getSchemaBuilder();
        $schema->create('platform_admins', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->boolean('is_active');
        });
        $this->central->table('platform_admins')->insert(['id' => self::AUTHORITY, 'is_active' => true]);
        $schema->create('businesses', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('tenant_id')->unique();
        });
        $schema->create('subscriptions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id');
            $table->text('entitlement_snapshot');
        });
        $json = json_encode($policy->toArray(), JSON_THROW_ON_ERROR);
        $this->central->table('businesses')->insert(['id' => self::BUSINESS, 'tenant_id' => self::TENANT]);
        $this->central->table('subscriptions')->insert([
            'id' => self::SUBSCRIPTION, 'business_id' => self::BUSINESS, 'entitlement_snapshot' => $json,
        ]);
        $this->central->table('hosted_entitlement_publication_candidates')->insert([
            'id' => self::PUBLICATION, 'tenant_id' => self::TENANT, 'subscription_id' => self::SUBSCRIPTION,
            'prior_active_revision' => 0, 'revision' => 1, 'review_digest' => $digest,
            'approval_reference_id' => self::APPROVAL, 'state' => 'requested', 'pending_policy' => $json,
        ]);
    }

    public function test_candidate_reference_is_not_approval_and_exact_scope_reads_centrally(): void
    {
        self::assertNull($this->ledger->findInitial($this->publication, $this->now));

        $this->record();
        $verified = $this->ledger->findInitial($this->publication, $this->now);

        self::assertNotNull($verified);
        self::assertSame($this->approval->planDigest, $verified->planDigest);
        self::assertSame(self::APPROVAL, $verified->auditReference);
        self::assertSame(self::AUTHORITY, $this->central->table(HostedRolloutApprovalLedger::TABLE)->value('authority_reference_id'));
        self::assertFalse($this->tenant->getSchemaBuilder()->hasTable(HostedRolloutApprovalLedger::TABLE));
        self::assertSame(0, $this->central->table('hosted_effective_publication_confirmations')->count());
    }

    public function test_exact_replay_is_rejected_and_history_is_unchanged(): void
    {
        $this->record();
        try {
            $this->record();
            self::fail('Append-only approval must reject duplicate recording.');
        } catch (LogicException) {
            self::assertSame(1, $this->central->table(HostedRolloutApprovalLedger::TABLE)->count());
            self::assertSame(self::AUTHORITY, $this->central->table(HostedRolloutApprovalLedger::TABLE)->value('authority_reference_id'));
        }
    }

    public function test_expiry_boundary_does_not_remove_audit_history(): void
    {
        $this->record();

        self::assertNull($this->ledger->findInitial($this->publication, $this->approval->expiresAt));
        self::assertSame(1, $this->central->table(HostedRolloutApprovalLedger::TABLE)->count());
    }

    public function test_unrelated_authority_reference_cannot_replace_candidate_approval_reference(): void
    {
        $wrong = new HostedRolloutApproval($this->approval->planDigest, self::AUTHORITY, $this->now, $this->approval->expiresAt);
        try {
            $this->ledger->recordInitial($this->publication, $wrong, self::AUTHORITY, $this->now);
            self::fail('Only the exact recorded candidate approval reference is accepted.');
        } catch (InvalidArgumentException) {
            self::assertSame(0, $this->central->table(HostedRolloutApprovalLedger::TABLE)->count());
        }
    }

    public function test_staging_drift_and_corrupt_stored_scope_do_not_return_approval(): void
    {
        $this->record();
        $subscriptions = $this->central->table('subscriptions');
        $original = $subscriptions->value('entitlement_snapshot');
        $advanced = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
        $advanced['entitlement_version'] = 2;
        $subscriptions->update(['entitlement_snapshot' => json_encode($advanced, JSON_THROW_ON_ERROR)]);
        self::assertNull($this->ledger->findInitial($this->publication, $this->now));

        $subscriptions->update(['entitlement_snapshot' => $original]);
        $this->central->table(HostedRolloutApprovalLedger::TABLE)->update(['plan_digest' => str_repeat('f', 64)]);
        self::assertNull($this->ledger->findInitial($this->publication, $this->now));
    }

    public function test_overlong_window_cannot_be_recorded(): void
    {
        $wrong = new HostedRolloutApproval($this->approval->planDigest, self::APPROVAL, $this->now, $this->now->modify('+86401 seconds'));
        try {
            $this->ledger->recordInitial($this->publication, $wrong, self::AUTHORITY, $this->now);
            self::fail('Approval window must be bounded.');
        } catch (InvalidArgumentException) {
            self::assertNull($this->ledger->findInitial($this->publication, $this->now));
        }
    }

    public function test_issuer_records_exact_scoped_confirmation_from_authenticated_platform_admin(): void
    {
        $actor = new PlatformAdmin;
        $actor->forceFill(['id' => self::AUTHORITY, 'is_active' => true]);
        $gate = new Gate(new Container, fn () => null);
        $gate->define(HostedRolloutApprovalIssuer::ABILITY, function (PlatformAdmin $user, HostedEntitlementPublication $publication, string $digest): bool {
            return $this->central->transactionLevel() === 1
                && $user->getAuthIdentifier() === self::AUTHORITY
                && $publication->tenantId === self::TENANT && $publication->subscriptionId === self::SUBSCRIPTION
                && $publication->publicationId === self::PUBLICATION && $digest === $this->approval->planDigest;
        });

        $receipt = $this->issuer($actor, $gate)->approveInitial($this->publication, $this->approval->planDigest, self::APPROVAL);

        self::assertSame(self::AUTHORITY, $this->central->table(HostedRolloutApprovalLedger::TABLE)->value('authority_reference_id'));
        self::assertSame(900, $receipt->expiresAt->getTimestamp() - $receipt->approvedAt->getTimestamp());
        self::assertSame($receipt->auditReference, $this->ledger->findInitial($this->publication, $receipt->approvedAt)?->auditReference);
        self::assertSame(0, $this->central->table('hosted_effective_publication_confirmations')->count());
    }

    public function test_issuer_denies_when_platform_ability_is_unregistered(): void
    {
        $actor = new PlatformAdmin;
        $actor->forceFill(['id' => self::AUTHORITY, 'is_active' => true]);

        $this->assertIssuerDenied($this->issuer($actor, new Gate(new Container, fn () => null)));
    }

    public function test_issuer_does_not_use_guest_tenant_user_or_remembered_session(): void
    {
        $gate = new Gate(new Container, fn () => null);
        $gate->define(HostedRolloutApprovalIssuer::ABILITY, fn () => true);
        $actor = new PlatformAdmin;
        $actor->forceFill(['id' => self::AUTHORITY, 'is_active' => true]);

        $this->assertIssuerDenied($this->issuer(null, $gate));
        $this->assertIssuerDenied($this->issuer(new User, $gate));
        $this->assertIssuerDenied($this->issuer($actor, $gate, true));
    }

    public function test_issuer_requires_live_admin_record_even_when_session_and_gate_allow(): void
    {
        $actor = new PlatformAdmin;
        $actor->forceFill(['id' => self::AUTHORITY, 'is_active' => true]);
        $gate = new Gate(new Container, fn () => null);
        $gate->define(HostedRolloutApprovalIssuer::ABILITY, fn () => true);
        $this->central->table('platform_admins')->update(['is_active' => false]);

        $this->assertIssuerDenied($this->issuer($actor, $gate));
    }

    public function test_issuer_rejects_plan_digest_or_candidate_reference_drift(): void
    {
        $actor = new PlatformAdmin;
        $actor->forceFill(['id' => self::AUTHORITY, 'is_active' => true]);
        $gate = new Gate(new Container, fn () => null);
        $gate->define(HostedRolloutApprovalIssuer::ABILITY, fn () => true);
        foreach ([[str_repeat('f', 64), self::APPROVAL], [$this->approval->planDigest, self::AUTHORITY]] as [$digest, $reference]) {
            try {
                $this->issuer($actor, $gate)->approveInitial($this->publication, $digest, $reference);
                self::fail('The approval request must match the exact staged plan and reference.');
            } catch (InvalidArgumentException) {
                self::assertSame(0, $this->central->table(HostedRolloutApprovalLedger::TABLE)->count());
            }
        }
    }

    private function assertIssuerDenied(HostedRolloutApprovalIssuer $issuer): void
    {
        try {
            $issuer->approveInitial($this->publication, $this->approval->planDigest, self::APPROVAL);
            self::fail('The untrusted actor must not issue an approval.');
        } catch (AuthorizationException) {
            self::assertSame(0, $this->central->table(HostedRolloutApprovalLedger::TABLE)->count());
        }
    }

    private function issuer(PlatformAdmin|User|null $actor, Gate $gate, bool $remembered = false): HostedRolloutApprovalIssuer
    {
        $guard = $this->createMock(SessionGuard::class);
        $guard->method('user')->willReturn($actor);
        $guard->method('viaRemember')->willReturn($remembered);
        $auth = $this->createMock(AuthFactory::class);
        $auth->expects($this->once())->method('guard')->with('platform')->willReturn($guard);

        return new HostedRolloutApprovalIssuer($auth, $gate, $this->ledger);
    }

    private function record(): void
    {
        $this->ledger->recordInitial($this->publication, $this->approval, self::AUTHORITY, $this->now);
    }
}
