<?php

namespace App\Services\Subscriptions;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use LogicException;

final class HostedEntitlementSuccessors
{
    public const CENTRAL = 'hosted_entitlement_successors';

    public const TENANT = 'tenant_entitlement_successor_receipts';

    public static function ready(Connection $central, Connection $tenant): bool
    {
        $c = $central->getSchemaBuilder()->hasTable(self::CENTRAL);
        $t = $tenant->getSchemaBuilder()->hasTable(self::TENANT);
        if ($c !== $t) {
            throw new LogicException('Entitlement successor schema is not available in both stores.');
        }

        return $c;
    }

    /** Resolve only exact committed releases. Pending records never become operational authority. */
    public function current(Connection $central, Connection $tenant, HostedEntitlementPublication $initial, int $releasedAt, ?HostedEntitlementPublication $retry = null): array
    {
        if (! self::ready($central, $tenant)) {
            return [$initial, $releasedAt];
        }

        $current = $initial;
        $matched = [];
        foreach ($central->table(self::CENTRAL)->where('subscription_id', $initial->subscriptionId)
            ->whereNotNull('released_at_epoch')->orderBy('revision')->lockForUpdate()->get() as $row) {
            $approved = (int) $row->approved_at_epoch;
            $expires = (int) $row->expires_at_epoch;
            $released = (int) $row->released_at_epoch;
            if ($approved < $releasedAt || $expires <= $approved || $expires - $approved > 900
                || $released < $approved || $released >= $expires || $released > time()
                || ! self::isActor($row->approved_by) || ! self::isActor($row->released_by)) {
                throw new LogicException('Entitlement successor has invalid release evidence.');
            }
            $policy = app(EntitlementResolver::class)->resolveSubscription($row->policy_document);
            if ($policy === null) {
                throw new LogicException('Entitlement successor policy is missing.');
            }
            $next = HostedEntitlementPublication::request(
                $row->publication_id, $initial->tenantId, $initial->subscriptionId,
                $current->revision, $policy, $row->review_digest,
            );
            $this->assertExact($tenant, $current, $next, $row);
            $matched[$next->publicationId] = true;
            $current = $next;
            $releasedAt = $released;
        }

        foreach ($tenant->table(self::TENANT)->where('subscription_id', $initial->subscriptionId)->lockForUpdate()->get() as $receipt) {
            if (isset($matched[$receipt->publication_id])) {
                continue;
            }
            if ($retry === null) {
                throw new LogicException('An unconfirmed successor receipt requires an authorized exact retry.');
            }
            $this->assertTransition($current, $retry);
            if ($receipt->publication_id !== $retry->publicationId || $receipt->tenant_id !== $retry->tenantId
                || (int) $receipt->revision !== $retry->revision || $receipt->review_digest !== $retry->digest
                || $receipt->plan_digest !== (new HostedRolloutPlanner($retry, $current->digest))->digest()
                || $receipt->quota_document !== $retry->tenantQuotaCandidate()) {
                throw new LogicException('An unmatched tenant successor receipt cannot authorize a publication.');
            }
        }

        return [$current, $releasedAt];
    }

    public function assertExact(Connection $tenant, HostedEntitlementPublication $prior, HostedEntitlementPublication $next, object $row): void
    {
        $this->assertTransition($prior, $next);
        $plan = (new HostedRolloutPlanner($next, $prior->digest))->digest();
        $quota = $next->tenantQuotaCandidate();
        $tenantReceipt = $tenant->table(self::TENANT)->where('publication_id', $next->publicationId)->lockForUpdate()->first();
        if ($next->publicationId !== $row->publication_id || $next->tenantId !== $row->tenant_id
            || $next->subscriptionId !== $row->subscription_id || (int) $row->prior_revision !== $prior->revision
            || (int) $row->revision !== $next->revision || $row->prior_digest !== $prior->digest
            || $row->review_digest !== $next->digest || $row->plan_digest !== $plan
            || $row->policy_document !== self::document($next) || $row->quota_digest !== hash('sha256', $quota)
            || $tenantReceipt === null || $tenantReceipt->tenant_id !== $next->tenantId
            || $tenantReceipt->subscription_id !== $next->subscriptionId || (int) $tenantReceipt->revision !== $next->revision
            || $tenantReceipt->review_digest !== $next->digest || $tenantReceipt->plan_digest !== $plan
            || $tenantReceipt->quota_document !== $quota) {
            throw new LogicException('Entitlement successor does not have matching central and tenant evidence.');
        }
    }

    public function assertTransition(HostedEntitlementPublication $prior, HostedEntitlementPublication $next): void
    {
        $priorPolicy = $prior->reviewedPolicy()->toArray();
        $nextPolicy = $next->reviewedPolicy()->toArray();
        if ($next->state !== EntitlementPublicationState::Requested || $next->tenantId !== $prior->tenantId || $next->subscriptionId !== $prior->subscriptionId
            || $next->priorActiveRevision !== $prior->revision || $next->revision !== $prior->revision + 1) {
            throw new InvalidArgumentException('The successor must advance the exact current subscription revision.');
        }
        if ($priorPolicy['edition'] === 'desktop_only') {
            // Existing independent installations retain their allocations.
            // Capacity changes first need an explicit reallocation workflow.
            foreach (['max_active_users', 'max_branches', 'max_windows_devices', 'max_lan_terminals'] as $resource) {
                if ($priorPolicy[$resource] !== $nextPolicy[$resource]) {
                    throw new InvalidArgumentException('Standalone capacity changes require an approved allocation transition.');
                }
            }
        }
        // Topology changes need the separate, consented edition-transition
        // workflow; approval of an entitlement revision is not data consent.
        foreach (['edition', 'web', 'desktop', 'mobile', 'desktop_cloud_sync'] as $key) {
            if ($nextPolicy[$key] !== $priorPolicy[$key]) {
                throw new InvalidArgumentException('A change of application topology needs the edition transition workflow.');
            }
        }
    }

    public static function document(HostedEntitlementPublication $publication): string
    {
        return json_encode($publication->reviewedPolicy()->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public static function isActor(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $value) === 1;
    }
}
