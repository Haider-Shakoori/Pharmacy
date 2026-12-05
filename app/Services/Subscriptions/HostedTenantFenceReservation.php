<?php

namespace App\Services\Subscriptions;

use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;
use LogicException;

/**
 * Dormant reservation only. A recorded fence does not yet stop requests,
 * grant rights, promote a shadow, or assert an atomic cross-store transition.
 */
final readonly class HostedTenantFenceReservation
{
    private const TABLE = 'tenant_entitlement_rollout_fences';

    public function __construct(
        private TenantContext $context,
        private DatabaseManager $database,
    ) {}

    /**
     * Approval and central observations must be obtained by a trusted
     * coordinator. They are not HTTP inputs. Only the first local transition,
     * from the matching initial shadow at epoch zero, is supported.
     */
    public function reserveInitial(
        HostedEntitlementPublication $publication,
        HostedRolloutStoreObservation $expectedCentral,
        HostedRolloutStoreObservation $expectedTenant,
        HostedRolloutApproval $approval,
        DateTimeImmutable $serverNow,
        bool $stagedContractStillMatches,
    ): HostedTenantFenceReceipt {
        if ($publication->state !== EntitlementPublicationState::Requested || $publication->priorActiveRevision !== 0
            || ! $this->context->has() || $this->context->id() !== $publication->tenantId
            || $expectedTenant->epoch !== 0 || $expectedCentral->epoch < 1 || $expectedCentral->epoch > 2_147_483_647) {
            throw new LogicException('Reservation requires the matching initial hosted tenant rollout.');
        }

        $decision = (new HostedRolloutPlanner($publication, null))->plan(
            $expectedCentral, $expectedTenant, $approval, $serverNow, $stagedContractStillMatches,
        );
        if ($decision->step !== HostedRolloutStep::HoldTenantFence) {
            throw new LogicException('A current approved hold step is required.');
        }

        $tenant = $this->database->connection(TenantQuotaGuard::CONNECTION);
        if ($tenant->getName() !== TenantQuotaGuard::CONNECTION || $tenant->transactionLevel() !== 0) {
            throw new LogicException('Tenant fence reservation requires a fresh tenant transaction.');
        }

        return $tenant->transaction(function () use ($tenant, $publication, $decision, $expectedCentral, $approval): HostedTenantFenceReceipt {
            $quota = $tenant->table(TenantQuotaGuard::TABLE)->where('id', 1);
            (clone $quota)->update(['id' => 1]);
            $current = $quota->lockForUpdate()->first(['active_quota_policy']);
            if ($current === null || $current->active_quota_policy !== null) {
                throw new LogicException('Reservation cannot overwrite effective tenant quota state.');
            }

            $receiptQuery = $tenant->table('tenant_entitlement_publication_receipts');
            $receipt = (clone $receiptQuery)->where('publication_id', $publication->publicationId)->lockForUpdate()->first();
            $quotaDocument = $publication->tenantQuotaCandidate();
            if ($receipt === null || $receipt->publication_id !== $publication->publicationId
                || $receipt->tenant_id !== $publication->tenantId || $receipt->subscription_id !== $publication->subscriptionId
                || (string) $receipt->revision !== (string) $publication->revision || $receipt->review_digest !== $publication->digest
                || $receipt->observed_state !== 'shadow' || $receipt->confirmation_id !== null
                || $receipt->quota_document !== $quotaDocument
                || $receiptQuery->where('publication_id', '<>', $publication->publicationId)->lockForUpdate()->first() !== null) {
                throw new LogicException('The local initial shadow is missing or conflicts.');
            }

            $quotaDigest = hash('sha256', $quotaDocument);
            $record = [
                'id' => 1,
                'epoch' => 1,
                'central_epoch' => $expectedCentral->epoch,
                'publication_id' => $publication->publicationId,
                'tenant_id' => $publication->tenantId,
                'subscription_id' => $publication->subscriptionId,
                'revision' => $publication->revision,
                'review_digest' => $publication->digest,
                'plan_digest' => $decision->planDigest,
                'quota_digest' => $quotaDigest,
                'approval_reference_id' => $approval->auditReference,
                'approved_utc' => $approval->approvedAt->format('U.u'),
                'expires_utc' => $approval->expiresAt->format('U.u'),
            ];
            $fences = $tenant->table(self::TABLE);
            $existing = (clone $fences)->lockForUpdate()->first();
            if ($existing === null) {
                $fences->insert($record);
            } else {
                $stored = (array) $existing;
                foreach ($record as $key => $value) {
                    if (! isset($stored[$key]) || (is_int($value) ? (string) $stored[$key] !== (string) $value : $stored[$key] !== $value)) {
                        throw new LogicException('Conflicting tenant fence reservation; retain evidence for manual review.');
                    }
                }
                if ((clone $fences)->where('id', '<>', 1)->lockForUpdate()->first() !== null) {
                    throw new LogicException('Multiple tenant fence reservations conflict.');
                }
            }

            return new HostedTenantFenceReceipt($publication->publicationId, 1, $expectedCentral->epoch, $decision->planDigest);
        });
    }
}
