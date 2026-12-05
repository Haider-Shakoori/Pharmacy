<?php

namespace App\Services\Subscriptions;

use App\Models\HostedEntitlementPublicationCandidate;
use InvalidArgumentException;
use LogicException;

final readonly class HostedEntitlementPublicationQueue
{
    public function __construct(private EntitlementResolver $resolver) {}

    /**
     * Add one immutable initial request on the central connection.
     *
     * Approval reference must come from separately authenticated and audited
     * server-side approval. No controller should forward an untrusted ID or
     * invoke this repository before such a gate is implemented.
     */
    public function append(
        HostedEntitlementPublication $publication,
        string $verifiedApprovalReference,
    ): HostedEntitlementPublicationCandidate {
        if ($publication->state !== EntitlementPublicationState::Requested || $publication->priorActiveRevision !== 0) {
            throw new InvalidArgumentException('Only an initial requested publication can be queued.');
        }
        if (preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $verifiedApprovalReference) !== 1) {
            throw new InvalidArgumentException('A scoped approval reference is required.');
        }

        $model = new HostedEntitlementPublicationCandidate;
        $db = $model->getConnection();
        if ($db->getName() !== 'central') {
            throw new LogicException('Publication candidates require the central connection.');
        }

        return $db->transaction(function () use ($publication, $verifiedApprovalReference, $model, $db): HostedEntitlementPublicationCandidate {
            // Match the existing business-before-subscription lock order.
            $business = $db->table('businesses')->where('tenant_id', $publication->tenantId)
                ->lockForUpdate()->first(['id', 'tenant_id']);
            if ($business === null || $business->tenant_id !== $publication->tenantId) {
                throw new InvalidArgumentException('Publication subject does not match the central tenant.');
            }

            $subscription = $db->table('subscriptions')->where('business_id', $business->id)
                ->where('id', $publication->subscriptionId)->lockForUpdate()->first(['id', 'entitlement_snapshot']);
            if ($subscription === null || $subscription->id !== $publication->subscriptionId) {
                throw new InvalidArgumentException('Publication subject does not match the central subscription.');
            }

            $staged = $this->resolver->resolveSubscription($subscription->entitlement_snapshot);
            if ($staged === null) {
                throw new InvalidArgumentException('A pending publication requires an explicit staged entitlement.');
            }

            $reviewed = HostedEntitlementPublication::request(
                $publication->publicationId, $publication->tenantId, $publication->subscriptionId,
                $publication->priorActiveRevision, $staged, $publication->digest,
            );
            if ($publication->revision !== $reviewed->revision) {
                throw new InvalidArgumentException('Publication revision does not match the current staged entitlement.');
            }

            $sameId = $model->newQuery()->whereKey($publication->publicationId)->lockForUpdate()->first();
            if ($sameId !== null) {
                $this->assertIdentical($sameId, $reviewed, $staged, $verifiedApprovalReference);

                return $sameId;
            }

            // Terminal state writers do not yet exist, so any different row
            // for this subscription is a conflict, not a new eligible revision.
            if ($model->newQuery()->where('tenant_id', $publication->tenantId)->where('subscription_id', $publication->subscriptionId)
                ->lockForUpdate()->first(['id']) !== null) {
                throw new InvalidArgumentException('A publication request is already reserved for this subscription.');
            }

            $db->table($model->getTable())->insert([
                'id' => $reviewed->publicationId,
                'tenant_id' => $reviewed->tenantId,
                'subscription_id' => $reviewed->subscriptionId,
                'prior_active_revision' => $reviewed->priorActiveRevision,
                'revision' => $reviewed->revision,
                'review_digest' => $reviewed->digest,
                'approval_reference_id' => $verifiedApprovalReference,
                'state' => EntitlementPublicationState::Requested->value,
                'pending_policy' => json_encode($staged->toArray(), JSON_THROW_ON_ERROR),
            ]);

            return $model->newQuery()->findOrFail($reviewed->publicationId);
        }, attempts: 3);
    }

    private function assertIdentical(
        HostedEntitlementPublicationCandidate $record,
        HostedEntitlementPublication $publication,
        EntitlementPolicy $staged,
        string $verifiedApprovalReference,
    ): void {
        if ($record->getKey() !== $publication->publicationId || $record->tenant_id !== $publication->tenantId
            || $record->subscription_id !== $publication->subscriptionId || $record->revision !== $publication->revision
            || $record->prior_active_revision !== $publication->priorActiveRevision
            || $record->getRawOriginal('state') !== EntitlementPublicationState::Requested->value
            || $record->approval_reference_id !== $verifiedApprovalReference || ! is_string($record->review_digest)
            || ! hash_equals($publication->digest, $record->review_digest)) {
            throw new InvalidArgumentException('Stored publication does not match the exact approved request.');
        }

        $recorded = $this->resolver->resolveSubscription($record->getRawOriginal('pending_policy'));
        if ($recorded === null || $staged->toArray() !== $recorded->toArray()) {
            throw new InvalidArgumentException('Stored publication policy does not match the exact approved request.');
        }
    }
}
