<?php

namespace App\Services\Subscriptions;

use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;
use LogicException;

/**
 * Dormant initial-rollout reservation. It records coordination state only;
 * it does not fence HTTP traffic, confirm an entitlement, or enable a policy.
 */
final readonly class HostedCentralRolloutReservation
{
    public function __construct(
        private DatabaseManager $database,
        private EntitlementResolver $resolver,
    ) {}

    public function holdInitial(
        HostedEntitlementPublication $pending,
        HostedRolloutApproval $verifiedApproval,
        HostedRolloutStoreObservation $verifiedTenantShadow,
        DateTimeImmutable $serverNow,
    ): HostedCentralRolloutReservationReceipt {
        $planner = new HostedRolloutPlanner($pending, null);
        $ready = new HostedRolloutStoreObservation(HostedRolloutPhase::Ready, 0, 0, null);
        if ($verifiedTenantShadow->phase !== HostedRolloutPhase::ShadowInstalled || $verifiedTenantShadow->epoch !== 0
            || $planner->plan($ready, $verifiedTenantShadow, $verifiedApproval, $serverNow, true)->step !== HostedRolloutStep::HoldCentralFence) {
            throw new LogicException('Exact approved initial shadow evidence is required.');
        }

        $central = $this->database->connection('central');
        if ($central->getName() !== 'central' || $central->transactionLevel() !== 0) {
            throw new LogicException('The reservation requires a fresh central transaction.');
        }

        return $central->transaction(function () use ($central, $pending, $verifiedApproval, $planner): HostedCentralRolloutReservationReceipt {
            $business = $central->table('businesses')->where('tenant_id', $pending->tenantId)->lockForUpdate()->first(['id']);
            $subscription = $business === null ? null : $central->table('subscriptions')->where('business_id', $business->id)
                ->where('id', $pending->subscriptionId)->lockForUpdate()->first(['entitlement_snapshot']);
            $staged = $subscription === null ? null : $this->resolver->resolveSubscription($subscription->entitlement_snapshot);

            if ($staged === null || ! hash_equals($pending->digest, HostedEntitlementPublication::reviewDigest(
                $pending->publicationId, $pending->tenantId, $pending->subscriptionId, 0, $staged,
            ))) {
                throw new LogicException('The staged contract no longer matches the approval.');
            }

            $candidate = $central->table('hosted_entitlement_publication_candidates')->where('id', $pending->publicationId)
                ->lockForUpdate()->first();
            if ($candidate === null || $candidate->tenant_id !== $pending->tenantId
                || $candidate->subscription_id !== $pending->subscriptionId || $candidate->state !== EntitlementPublicationState::Requested->value
                || (string) $candidate->revision !== (string) $pending->revision || (string) $candidate->prior_active_revision !== '0'
                || $candidate->review_digest !== $pending->digest || $candidate->approval_reference_id !== $verifiedApproval->auditReference) {
                throw new LogicException('No matching durable approval candidate exists.');
            }
            if ($central->table('hosted_effective_publication_confirmations')->where('subscription_id', $pending->subscriptionId)
                ->lockForUpdate()->first(['subscription_id']) !== null) {
                throw new LogicException('An effective publication already exists.');
            }

            $expected = [
                'subscription_id' => $pending->subscriptionId,
                'tenant_id' => $pending->tenantId,
                'publication_id' => $pending->publicationId,
                'review_digest' => $pending->digest,
                'plan_digest' => $planner->digest(),
                'approval_reference_id' => $verifiedApproval->auditReference,
                'epoch' => 1,
            ];
            $reservations = $central->table('hosted_central_rollout_reservations');
            $previous = (clone $reservations)->where('subscription_id', $pending->subscriptionId)->lockForUpdate()->first();
            if ($previous === null) {
                $reservations->insert($expected);
            } else {
                foreach ($expected as $key => $value) {
                    $actual = $previous->{$key} ?? null;
                    if ($key === 'epoch' ? (string) $actual !== (string) $value : $actual !== $value) {
                        throw new LogicException('A conflicting central rollout reservation exists.');
                    }
                }
            }

            return new HostedCentralRolloutReservationReceipt($pending->publicationId, $pending->digest, 1);
        });
    }
}
