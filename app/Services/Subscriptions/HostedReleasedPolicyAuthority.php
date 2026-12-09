<?php

namespace App\Services\Subscriptions;

use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use InvalidArgumentException;
use LogicException;

/**
 * Released-policy authority. A caller must authenticate its subject first.
 * Retains central and tenant locks while the callback performs central-only
 * work. No staged policy, missing hold or observation can grant rights.
 */
final readonly class HostedReleasedPolicyAuthority
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $context,
        private EntitlementResolver $resolver,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(EntitlementPolicy, Connection, int): T  $operation
     * @return T
     */
    public function withReleased(string $tenantId, string $subscriptionId, Closure $operation, ?HostedEntitlementPublication $retrySuccessor = null): mixed
    {
        $central = $this->database->connection('central');
        $tenant = $this->database->connection('tenant');
        if (! $this->context->has() || $this->context->id() !== $tenantId
            || $central->getName() !== 'central' || $tenant->getName() !== 'tenant'
            || $central === $tenant || $central->transactionLevel() !== 0 || $tenant->transactionLevel() !== 0) {
            throw $this->unavailable();
        }

        return $central->transaction(function () use ($central, $tenant, $tenantId, $subscriptionId, $operation, $retrySuccessor): mixed {
            $businesses = $central->table('businesses')->where('tenant_id', $tenantId);
            (clone $businesses)->update(['id' => new Expression('id')]);
            $business = $this->one($businesses);
            $this->one($central->table('subscriptions')->where('id', $subscriptionId)->where('business_id', $business->id));

            $hold = $this->one($central->table(HostedCentralWriteHoldRehearsal::TABLE)->where('subscription_id', $subscriptionId));
            $pointer = $this->one($central->table('hosted_effective_publication_confirmations')->where('subscription_id', $subscriptionId));
            $reservation = $this->one($central->table('hosted_central_rollout_reservations')->where('subscription_id', $subscriptionId));
            try {
                $policy = $this->resolver->resolveSubscription($pointer->effective_policy);
            } catch (InvalidArgumentException) {
                throw $this->unavailable();
            }
            $release = $pointer->confirmation_id;
            if ($policy === null || ! is_string($release) || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $release) !== 1
                || (string) $pointer->prior_active_revision !== '0' || $hold->released_confirmation_id !== $release) {
                throw $this->unavailable();
            }
            try {
                $publication = HostedEntitlementPublication::request(
                    $pointer->publication_id, $tenantId, $subscriptionId, 0, $policy, $pointer->review_digest,
                );
            } catch (InvalidArgumentException) {
                throw $this->unavailable();
            }
            $planDigest = (new HostedRolloutPlanner($publication, null))->digest();
            foreach ([$hold, $pointer, $reservation] as $row) {
                if ($row->tenant_id !== $tenantId || $row->subscription_id !== $subscriptionId
                    || $row->publication_id !== $publication->publicationId) {
                    throw $this->unavailable();
                }
            }
            if ((string) $pointer->revision !== (string) $publication->revision
                || (string) $reservation->epoch !== '1' || $reservation->review_digest !== $publication->digest
                || $hold->plan_digest !== $planDigest || $reservation->plan_digest !== $planDigest) {
                throw $this->unavailable();
            }

            $approval = $this->one($central->table(HostedRolloutApprovalLedger::TABLE)->where('publication_id', $publication->publicationId));
            $releasedAt = $hold->released_at_epoch;
            if ((! is_int($releasedAt) && ! is_string($releasedAt))
                || preg_match('/\A[1-9][0-9]{0,11}\z/', (string) $releasedAt) !== 1
                || preg_match('/\A[1-9][0-9]{0,11}\z/', (string) $approval->approved_at_epoch) !== 1
                || preg_match('/\A[1-9][0-9]{0,11}\z/', (string) $approval->expires_at_epoch) !== 1
                || (int) $approval->expires_at_epoch - (int) $approval->approved_at_epoch > 86_400
                || (int) $releasedAt < (int) $approval->approved_at_epoch
                || (int) $releasedAt >= (int) $approval->expires_at_epoch
                || $approval->tenant_id !== $tenantId || $approval->subscription_id !== $subscriptionId
                || (string) $approval->revision !== (string) $publication->revision
                || $approval->review_digest !== $publication->digest || $approval->plan_digest !== $planDigest
                || $approval->approval_reference_id !== $reservation->approval_reference_id
                || ! is_string($approval->authority_reference_id)
                || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $approval->authority_reference_id) !== 1) {
                throw $this->unavailable();
            }

            return $tenant->transaction(function () use ($central, $tenant, $publication, $planDigest, $release, $approval, $operation, $releasedAt, $retrySuccessor): mixed {
                $mutex = $tenant->table(TenantQuotaGuard::TABLE)->where('id', 1);
                (clone $mutex)->update(['id' => 1]);
                $state = $this->one($mutex);
                $hold = $this->one($tenant->table(HostedTenantWriteHoldRehearsal::TABLE));
                $fence = $this->one($tenant->table('tenant_entitlement_rollout_fences'));
                $receipt = $this->one($tenant->table('tenant_entitlement_publication_receipts'));

                foreach ([$hold, $fence, $receipt] as $row) {
                    if ($row->tenant_id !== $publication->tenantId || $row->publication_id !== $publication->publicationId) {
                        throw $this->unavailable();
                    }
                }
                foreach ([$fence, $receipt] as $row) {
                    if ($row->subscription_id !== $publication->subscriptionId || (string) $row->revision !== (string) $publication->revision
                        || $row->review_digest !== $publication->digest) {
                        throw $this->unavailable();
                    }
                }
                $quota = $publication->tenantQuotaCandidate();
                if ((string) $hold->id !== '1' || (string) $fence->id !== '1'
                    || (string) $fence->epoch !== '1' || (string) $fence->central_epoch !== '1'
                    || $hold->plan_digest !== $planDigest || $fence->plan_digest !== $planDigest
                    || $fence->approval_reference_id !== $approval->approval_reference_id
                    || $fence->approved_utc !== $approval->approved_at_epoch.'.000000'
                    || $fence->expires_utc !== $approval->expires_at_epoch.'.000000'
                    || $hold->released_confirmation_id !== $release || $receipt->confirmation_id !== $release
                    || $receipt->observed_state !== 'effective' || $receipt->quota_document !== $quota
                    || $fence->quota_digest !== hash('sha256', $quota)
                    || TenantActiveQuotaPolicy::fromStorage($state->active_quota_policy) != TenantActiveQuotaPolicy::fromStorage($quota)) {
                    throw $this->unavailable();
                }

                [$active, $activeReleasedAt] = app(HostedEntitlementSuccessors::class)->current($central, $tenant, $publication, (int) $releasedAt, $retrySuccessor);
                $result = app(ReleasedPolicyExecutionScope::class)->run($central, $tenant, $active,
                    fn () => $operation($active->reviewedPolicy(), $central, $activeReleasedAt));
                if ($central->transactionLevel() !== 1 || $tenant->transactionLevel() !== 1
                    || ! $this->context->has() || $this->context->id() !== $publication->tenantId) {
                    throw $this->unavailable();
                }

                return $result;
            });
        });
    }

    private function one(Builder $query): object
    {
        $rows = $query->limit(2)->lockForUpdate()->get();
        if ($rows->count() !== 1) {
            throw $this->unavailable();
        }

        return $rows->first();
    }

    private function unavailable(): LogicException
    {
        return new LogicException('A fully released matching publication is required.');
    }
}
