<?php

namespace Tests\Unit;

use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\HostedEntitlementPublication;
use App\Services\Subscriptions\HostedRolloutApproval;
use App\Services\Subscriptions\HostedRolloutPhase;
use App\Services\Subscriptions\HostedRolloutPlanner;
use App\Services\Subscriptions\HostedRolloutStep;
use App\Services\Subscriptions\HostedRolloutStoreObservation;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class HostedRolloutPlannerTest extends TestCase
{
    private const PUBLICATION = '01J00000000000000000000001';

    private const TENANT = '01J00000000000000000000002';

    private const SUBSCRIPTION = '01J00000000000000000000003';

    private const CONFIRMATION = '01J00000000000000000000004';

    private HostedEntitlementPublication $publication;

    private HostedRolloutPlanner $planner;

    private string $priorDigest;

    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $policy = EntitlementPolicy::fromArray([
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
        $digest = HostedEntitlementPublication::reviewDigest(self::PUBLICATION, self::TENANT, self::SUBSCRIPTION, 1, $policy);
        $this->publication = HostedEntitlementPublication::request(self::PUBLICATION, self::TENANT, self::SUBSCRIPTION, 1, $policy, $digest);
        $this->priorDigest = str_repeat('a', 64);
        $this->planner = new HostedRolloutPlanner($this->publication, $this->priorDigest);
        $this->now = new DateTimeImmutable('2026-12-05T13:10:00Z');
    }

    public function test_fresh_observations_plan_each_step_and_preserve_expected_cas_epochs(): void
    {
        $central = $this->side(HostedRolloutPhase::Ready, 8);
        $tenant = $this->side(HostedRolloutPhase::Ready, 11, true);
        $approval = $this->approval();
        $fixture = [
            [HostedRolloutStep::InstallTenantShadow, HostedRolloutPhase::Ready, HostedRolloutPhase::ShadowInstalled],
            [HostedRolloutStep::HoldCentralFence, HostedRolloutPhase::Held, HostedRolloutPhase::ShadowInstalled],
            [HostedRolloutStep::HoldTenantFence, HostedRolloutPhase::Held, HostedRolloutPhase::Held],
            [HostedRolloutStep::PromoteTenant, HostedRolloutPhase::Held, HostedRolloutPhase::EffectiveHeld],
            [HostedRolloutStep::ConfirmCentral, HostedRolloutPhase::EffectiveHeld, HostedRolloutPhase::EffectiveHeld],
            [HostedRolloutStep::ReleaseTenantFence, HostedRolloutPhase::EffectiveHeld, HostedRolloutPhase::EffectiveReleased],
            [HostedRolloutStep::ReleaseCentralFence, HostedRolloutPhase::EffectiveReleased, HostedRolloutPhase::EffectiveReleased],
        ];
        foreach ($fixture as [$step, $afterCentral, $afterTenant]) {
            $decision = $this->planner->plan($central, $tenant, $approval, $this->now, true);
            self::assertSame($step, $decision->step);
            self::assertSame($central->epoch, $decision->expectedCentral->epoch);
            self::assertSame($tenant->epoch, $decision->expectedTenant->epoch);
            self::assertSame($decision->step, $this->planner->plan($central, $tenant, $approval, $this->now, true)->step);
            // Fixture commits one observed store at a time. The planner itself
            // never writes either store or assumes the previous command landed.
            $central = $afterCentral === $central->phase ? $central : $this->side($afterCentral, $central->epoch + 1);
            $tenant = $afterTenant === $tenant->phase ? $tenant : $this->side($afterTenant, $tenant->epoch + 1, true);
        }

        self::assertSame(HostedRolloutStep::Complete, $this->planner->plan($central, $tenant, null, $this->now, false)->step);
    }

    public function test_missing_or_wrong_plan_approval_never_starts_even_shadow_install(): void
    {
        $central = $this->side(HostedRolloutPhase::Ready);
        $tenant = $this->side(HostedRolloutPhase::Ready, tenant: true);
        $wrongPlan = new HostedRolloutApproval(str_repeat('b', 64), self::CONFIRMATION, $this->now, $this->now->modify('+1 hour'));

        self::assertSame(HostedRolloutStep::WaitForApproval, $this->planner->plan($central, $tenant, null, $this->now, true)->step);
        self::assertSame(HostedRolloutStep::WaitForApproval, $this->planner->plan($central, $tenant, $wrongPlan, $this->now, true)->step);
    }

    public function test_expired_approval_or_changed_staged_contract_quarantines_partial_rollout(): void
    {
        $central = $this->side(HostedRolloutPhase::Held);
        $tenant = $this->side(HostedRolloutPhase::EffectiveHeld, tenant: true);
        $expired = new HostedRolloutApproval($this->planner->digest(), self::CONFIRMATION, $this->now->modify('-1 hour'), $this->now);

        self::assertSame(HostedRolloutStep::Quarantine, $this->planner->plan($central, $tenant, $expired, $this->now, true)->step);
        self::assertSame(HostedRolloutStep::Quarantine, $this->planner->plan($central, $tenant, $this->approval(), $this->now, false)->step);
    }

    public function test_mid_promotion_unknown_or_out_of_order_state_never_suggests_rollback_or_grant(): void
    {
        $central = $this->side(HostedRolloutPhase::Ready);
        $tenant = $this->side(HostedRolloutPhase::EffectiveReleased, tenant: true);

        self::assertSame(HostedRolloutStep::Quarantine, $this->planner->plan($central, null, $this->approval(), $this->now, true)->step);
        self::assertSame(HostedRolloutStep::Quarantine, $this->planner->plan($central, $tenant, $this->approval(), $this->now, true)->step);
    }

    public function test_exact_predecessor_digest_required_even_when_revision_matches(): void
    {
        $central = new HostedRolloutStoreObservation(HostedRolloutPhase::Ready, 8, 1, str_repeat('b', 64));
        $tenant = $this->side(HostedRolloutPhase::Ready, tenant: true);

        self::assertSame(HostedRolloutStep::Quarantine, $this->planner->plan($central, $tenant, $this->approval(), $this->now, true)->step);
    }

    public function test_matching_revision_with_different_confirmation_never_releases_fences(): void
    {
        $central = new HostedRolloutStoreObservation(
            HostedRolloutPhase::EffectiveHeld, 8, 2, $this->publication->digest,
            $this->publication->digest, confirmationId: self::PUBLICATION,
        );
        $tenant = $this->side(HostedRolloutPhase::EffectiveHeld, tenant: true);

        self::assertSame(HostedRolloutStep::Quarantine, $this->planner->plan($central, $tenant, $this->approval(), $this->now, true)->step);
    }

    private function side(HostedRolloutPhase $phase, int $epoch = 1, bool $tenant = false): HostedRolloutStoreObservation
    {
        return new HostedRolloutStoreObservation(
            $phase,
            $epoch,
            $phase->isEffective() ? 2 : 1,
            $phase->isEffective() ? $this->publication->digest : $this->priorDigest,
            $phase === HostedRolloutPhase::Ready ? null : $this->publication->digest,
            $tenant && $phase !== HostedRolloutPhase::Ready ? hash('sha256', $this->publication->tenantQuotaCandidate()) : null,
            $phase->isEffective() ? self::CONFIRMATION : null,
        );
    }

    private function approval(): HostedRolloutApproval
    {
        return new HostedRolloutApproval($this->planner->digest(), self::CONFIRMATION, $this->now, $this->now->modify('+1 hour'));
    }
}
