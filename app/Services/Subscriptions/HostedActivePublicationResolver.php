<?php

namespace App\Services\Subscriptions;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use LogicException;

final readonly class HostedActivePublicationResolver
{
    public function __construct(private EntitlementResolver $policyResolver) {}

    /**
     * The tenant connection must already have been bound by a trusted tenancy
     * context. No staged/pending source is read and no cross-database lock is
     * attempted. A result is observational and must not authorize operations.
     */
    public function observe(
        Connection $central,
        Connection $tenant,
        string $tenantId,
        string $subscriptionId,
    ): HostedActivePublicationObservation {
        if ($central->getName() !== 'central' || $tenant->getName() !== 'tenant'
            || $central->transactionLevel() !== 0 || $tenant->transactionLevel() !== 0) {
            throw new LogicException('Publication observation requires fresh central and tenant connection scopes.');
        }

        foreach ([$tenantId, $subscriptionId] as $id) {
            if (preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $id) !== 1) {
                throw new InvalidArgumentException('Invalid hosted publication subject.');
            }
        }

        $centralRow = $central->table('hosted_effective_publication_confirmations')->useWritePdo()
            ->where('subscription_id', $subscriptionId);
        $pointer = (clone $centralRow)->first();
        if ($pointer === null) {
            return HostedActivePublicationObservation::missing();
        }
        if ($pointer->tenant_id !== $tenantId || $pointer->subscription_id !== $subscriptionId
            || ! is_string($pointer->confirmation_id)
            || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $pointer->confirmation_id) !== 1) {
            throw new InvalidArgumentException('Central publication confirmation has an invalid subject.');
        }

        $policy = $this->policyResolver->resolveSubscription($pointer->effective_policy);
        if ($policy === null) {
            throw new InvalidArgumentException('Central publication confirmation has no effective policy.');
        }
        $publication = HostedEntitlementPublication::request(
            $pointer->publication_id, $tenantId, $subscriptionId, $this->storedRevision($pointer->prior_active_revision, 0),
            $policy, $pointer->review_digest,
        );
        if ($publication->revision !== $this->storedRevision($pointer->revision, 1)) {
            throw new InvalidArgumentException('Central publication confirmation has an invalid revision.');
        }

        $corroborated = $tenant->transaction(function () use ($tenant, $publication, $pointer): bool {
            $receipt = $tenant->table('tenant_entitlement_publication_receipts')->useWritePdo()
                ->where('publication_id', $publication->publicationId)->first();

            if ($receipt === null || $receipt->observed_state !== 'effective'
                || $receipt->publication_id !== $publication->publicationId
                || $receipt->tenant_id !== $publication->tenantId || $receipt->subscription_id !== $publication->subscriptionId
                || $this->storedRevision($receipt->revision, 1) !== $publication->revision || $receipt->review_digest !== $publication->digest
                || $receipt->confirmation_id !== $pointer->confirmation_id
                || $receipt->quota_document !== $publication->tenantQuotaCandidate()) {
                return false;
            }

            $activeQuota = TenantActiveQuotaPolicy::fromStorage($tenant->table(TenantQuotaGuard::TABLE)->useWritePdo()
                ->where('id', 1)->value('active_quota_policy'));

            return $activeQuota !== null && $activeQuota == TenantActiveQuotaPolicy::fromStorage($publication->tenantQuotaCandidate());
        });

        // Use a fresh primary read; this detects a central change while
        // observing the tenant, but does not make authorization atomic.
        if (! $corroborated || (array) $pointer !== (array) $centralRow->first()) {
            return HostedActivePublicationObservation::awaitingCorroboration();
        }

        return HostedActivePublicationObservation::corroborated($policy, $publication->revision, $publication->digest);
    }

    private function storedRevision(mixed $value, int $minimum): int
    {
        if ((! is_int($value) && ! is_string($value))
            || (is_string($value) && preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $value) !== 1)
            || (int) $value < $minimum || (int) $value > 2_147_483_647) {
            throw new InvalidArgumentException('Publication storage has an invalid revision.');
        }

        return (int) $value;
    }
}
