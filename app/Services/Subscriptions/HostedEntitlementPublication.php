<?php

namespace App\Services\Subscriptions;

use InvalidArgumentException;
use LogicException;

/**
 * Dormant cross-database protocol. It performs no writes and grants no rights.
 * A trusted publisher must supply readings from the appropriate locked rows.
 */
final readonly class HostedEntitlementPublication
{
    private function __construct(
        public string $publicationId,
        public string $tenantId,
        public string $subscriptionId,
        public int $priorActiveRevision,
        public int $revision,
        public string $digest,
        public EntitlementPublicationState $state,
        private EntitlementPolicy $policy,
    ) {}

    /**
     * Bind a separately approved request to its exact contract and predecessor.
     * Approval and locking are responsibilities of the caller, not this digest.
     */
    public static function request(
        string $publicationId,
        string $tenantId,
        string $subscriptionId,
        int $priorActiveRevision,
        EntitlementPolicy $stagedPolicy,
        string $reviewedDigest,
    ): self {
        $digest = self::reviewDigest($publicationId, $tenantId, $subscriptionId, $priorActiveRevision, $stagedPolicy);
        if (! hash_equals($digest, $reviewedDigest)) {
            throw new InvalidArgumentException('The publication does not match the reviewed contract.');
        }

        return new self(
            $publicationId, $tenantId, $subscriptionId, $priorActiveRevision,
            $stagedPolicy->toArray()['entitlement_version'], $digest, EntitlementPublicationState::Requested, $stagedPolicy,
        );
    }

    public static function reviewDigest(
        string $publicationId,
        string $tenantId,
        string $subscriptionId,
        int $priorActiveRevision,
        EntitlementPolicy $stagedPolicy,
    ): string {
        foreach ([$publicationId, $tenantId, $subscriptionId] as $id) {
            if (preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $id) !== 1) {
                throw new InvalidArgumentException('Publication identity requires a valid ULID tuple.');
            }
        }

        $stagedPolicy->assertPublishable();
        $policy = $stagedPolicy->toArray();
        if ($priorActiveRevision < 0 || $priorActiveRevision >= $policy['entitlement_version']) {
            throw new InvalidArgumentException('Publication must advance the last active revision.');
        }

        return hash('sha256', json_encode([
            'schema' => 'darmaltoon.hosted_entitlement_publication.v1',
            'publication_id' => $publicationId,
            'tenant_id' => $tenantId,
            'subscription_id' => $subscriptionId,
            'prior_active_revision' => $priorActiveRevision,
            'policy' => $policy,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Exact bytes for a tenant SHADOW record. The current tenant guard must
     * not read that data until a separate explicit tenant-local promotion.
     */
    /** The reviewed snapshot to persist, never a released authorization. */
    public function reviewedPolicy(): EntitlementPolicy
    {
        return $this->policy;
    }

    public function tenantQuotaCandidate(): string
    {
        if ($this->state === EntitlementPublicationState::Failed) {
            throw new LogicException('Failed publications must not be installed.');
        }

        $policy = $this->policy->toArray();

        return json_encode([
            'schema_version' => 1,
            'entitlement_version' => $this->revision,
            'max_active_users' => $policy['max_active_users'],
            'max_branches' => $policy['max_branches'],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * The caller reads this acknowledgement from the expected tenant after its
     * shadow installation transaction commits; never from an external request.
     */
    public function acknowledgeTenantInstallation(
        string $publicationId,
        string $tenantId,
        string $subscriptionId,
        int $revision,
        string $publicationDigest,
        string $committedQuotaCandidate,
    ): self {
        if ($this->state !== EntitlementPublicationState::Requested && $this->state !== EntitlementPublicationState::TenantInstalled) {
            throw new LogicException('Only pending publications can acknowledge tenant installation.');
        }

        if ($publicationId !== $this->publicationId || $tenantId !== $this->tenantId || $subscriptionId !== $this->subscriptionId
            || $revision !== $this->revision || ! hash_equals($this->digest, $publicationDigest)
            || ! hash_equals($this->tenantQuotaCandidate(), $committedQuotaCandidate)) {
            throw new InvalidArgumentException('The tenant acknowledgement does not match this publication.');
        }

        return $this->state === EntitlementPublicationState::TenantInstalled
            ? $this
            : $this->withState(EntitlementPublicationState::TenantInstalled);
    }

    /**
     * Run after independently confirming the tenant's explicit local promotion,
     * while re-reading the central predecessor and staged contract under lock.
     * The supplied tenant digest must come from the effective typed state, not
     * the previously acknowledged shadow record.
     */
    public function activate(
        int $currentActiveRevision,
        EntitlementPolicy $currentStagedPolicy,
        string $observedTenantPublicationDigest,
        string $observedTenantQuotaDocument,
    ): self {
        if ($this->state !== EntitlementPublicationState::TenantInstalled) {
            throw new LogicException('Activation requires confirmed tenant installation.');
        }

        if ($currentActiveRevision !== $this->priorActiveRevision || ! hash_equals($this->digest, $observedTenantPublicationDigest)
            || ! hash_equals($this->tenantQuotaCandidate(), $observedTenantQuotaDocument)
            || ! hash_equals($this->digest, self::reviewDigest(
                $this->publicationId, $this->tenantId, $this->subscriptionId, $currentActiveRevision, $currentStagedPolicy,
            ))) {
            throw new InvalidArgumentException('Publication no longer matches the central and tenant revisions.');
        }

        return $this->withState(EntitlementPublicationState::Active);
    }

    public function fail(): self
    {
        if ($this->state === EntitlementPublicationState::Active) {
            throw new LogicException('An active publication cannot be failed or revoked by this transition.');
        }

        return $this->state === EntitlementPublicationState::Failed ? $this : $this->withState(EntitlementPublicationState::Failed);
    }

    public function activePolicy(): ?EntitlementPolicy
    {
        return $this->state === EntitlementPublicationState::Active ? $this->policy : null;
    }

    private function withState(EntitlementPublicationState $state): self
    {
        return new self(
            $this->publicationId, $this->tenantId, $this->subscriptionId, $this->priorActiveRevision,
            $this->revision, $this->digest, $state, $this->policy,
        );
    }
}
