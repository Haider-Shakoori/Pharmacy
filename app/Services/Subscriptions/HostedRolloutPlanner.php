<?php

namespace App\Services\Subscriptions;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class HostedRolloutPlanner
{
    public function __construct(
        private HostedEntitlementPublication $pending,
        private ?string $priorDigest,
    ) {
        if ($pending->state !== EntitlementPublicationState::Requested
            || ($pending->priorActiveRevision === 0) !== ($priorDigest === null)
            || ($priorDigest !== null && preg_match('/\A[0-9a-f]{64}\z/', $priorDigest) !== 1)) {
            throw new InvalidArgumentException('Rollout planning requires an immutable pending request and exact predecessor.');
        }
    }

    public function digest(): string
    {
        return hash('sha256', json_encode([
            'schema' => 'darmaltoon.hosted_rollout.v1',
            'publication_digest' => $this->pending->digest,
            'prior_digest' => $this->priorDigest,
            'quota_digest' => $this->quotaDigest(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Pass independently verified, fresh observations. Historical output
     * does not authorize writes and cannot replace local CAS or fence guards.
     */
    public function plan(
        ?HostedRolloutStoreObservation $central,
        ?HostedRolloutStoreObservation $tenant,
        ?HostedRolloutApproval $approval,
        DateTimeImmutable $serverNow,
        bool $stagedContractStillMatches,
    ): HostedRolloutDecision {
        $decision = fn (HostedRolloutStep $step, string $reason): HostedRolloutDecision => new HostedRolloutDecision(
            $step, $this->digest(), $reason, $central, $tenant,
        );

        if ($central === null || $tenant === null) {
            return $decision(HostedRolloutStep::Quarantine, 'Unverified store state; retain all existing fences.');
        }

        if (! $this->matchesScope($central, false) || ! $this->matchesScope($tenant, true)
            || ($central->phase->isEffective() && $tenant->phase->isEffective() && $central->confirmationId !== $tenant->confirmationId)) {
            return $decision(HostedRolloutStep::Quarantine, 'Store revision, receipt or publication binding conflicts.');
        }

        $next = match ([$central->phase, $tenant->phase]) {
            [HostedRolloutPhase::Ready, HostedRolloutPhase::Ready] => HostedRolloutStep::InstallTenantShadow,
            [HostedRolloutPhase::Ready, HostedRolloutPhase::ShadowInstalled] => HostedRolloutStep::HoldCentralFence,
            [HostedRolloutPhase::Held, HostedRolloutPhase::ShadowInstalled] => HostedRolloutStep::HoldTenantFence,
            [HostedRolloutPhase::Held, HostedRolloutPhase::Held] => HostedRolloutStep::PromoteTenant,
            [HostedRolloutPhase::Held, HostedRolloutPhase::EffectiveHeld] => HostedRolloutStep::ConfirmCentral,
            [HostedRolloutPhase::EffectiveHeld, HostedRolloutPhase::EffectiveHeld] => HostedRolloutStep::ReleaseTenantFence,
            [HostedRolloutPhase::EffectiveHeld, HostedRolloutPhase::EffectiveReleased] => HostedRolloutStep::ReleaseCentralFence,
            [HostedRolloutPhase::EffectiveReleased, HostedRolloutPhase::EffectiveReleased] => HostedRolloutStep::Complete,
            default => HostedRolloutStep::Quarantine,
        };

        if ($next === HostedRolloutStep::Complete || $next === HostedRolloutStep::Quarantine) {
            return $decision($next, $next === HostedRolloutStep::Complete
                ? 'Both stores independently report the exact effective confirmation.'
                : 'Store state is out of sequence; do not retry a mutation.');
        }

        if (! $stagedContractStillMatches) {
            return $decision(HostedRolloutStep::Quarantine, 'The approved staged contract is no longer current.');
        }

        if ($approval === null || ! $approval->appliesTo($this->digest(), $serverNow)) {
            return $next === HostedRolloutStep::InstallTenantShadow
                ? $decision(HostedRolloutStep::WaitForApproval, 'Explicit scoped rollout approval is required.')
                : $decision(HostedRolloutStep::Quarantine, 'Existing rollout work has no current scoped approval.');
        }

        return $decision($next, 'Only the exact observed epochs and publication may be compared and set.');
    }

    private function quotaDigest(): string
    {
        return hash('sha256', $this->pending->tenantQuotaCandidate());
    }

    private function matchesScope(HostedRolloutStoreObservation $side, bool $tenant): bool
    {
        if (! $tenant && ($side->phase === HostedRolloutPhase::ShadowInstalled || $side->tenantQuotaDigest !== null)) {
            return false;
        }
        if ($side->phase !== HostedRolloutPhase::Ready && $side->boundPublicationDigest !== $this->pending->digest) {
            return false;
        }
        if ($tenant && $side->phase !== HostedRolloutPhase::Ready && $side->tenantQuotaDigest !== $this->quotaDigest()) {
            return false;
        }

        return $side->phase->isEffective()
            ? $side->activeRevision === $this->pending->revision && $side->activeDigest === $this->pending->digest
            : $side->activeRevision === $this->pending->priorActiveRevision && $side->activeDigest === $this->priorDigest;
    }
}
