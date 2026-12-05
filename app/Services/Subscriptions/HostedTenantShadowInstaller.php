<?php

namespace App\Services\Subscriptions;

use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class HostedTenantShadowInstaller
{
    public function __construct(
        private TenantContext $context,
        private DatabaseManager $database,
    ) {}

    /**
     * Installs a first, non-effective receipt. The caller must verify the
     * central approval and refresh the rollout plan before calling this
     * unregistered adapter. Neither an HTTP request nor an observation is
     * authorization to publish. This method never promotes policies.
     */
    public function installInitial(
        HostedEntitlementPublication $publication,
        HostedRolloutApproval $approval,
        DateTimeImmutable $serverNow,
    ): HostedEntitlementPublication {
        if ($publication->state !== EntitlementPublicationState::Requested
            || $publication->priorActiveRevision !== 0
            || ! $this->context->has()
            || $this->context->id() !== $publication->tenantId
            || ! $approval->appliesTo((new HostedRolloutPlanner($publication, null))->digest(), $serverNow)) {
            throw new LogicException('A current, scoped approval for the initial tenant shadow is required.');
        }

        $tenant = $this->database->connection(TenantQuotaGuard::CONNECTION);
        if ($tenant->getName() !== TenantQuotaGuard::CONNECTION || $tenant->transactionLevel() !== 0) {
            throw new LogicException('Shadow installation requires a fresh tenant transaction.');
        }

        return $tenant->transaction(function () use ($tenant, $publication): HostedEntitlementPublication {
            $quota = $tenant->table(TenantQuotaGuard::TABLE)->where('id', 1);
            // Serialize with quota writers, including SQLite fixtures that
            // do not support SELECT FOR UPDATE.
            (clone $quota)->update(['id' => 1]);
            $current = $quota->lockForUpdate()->first(['active_quota_policy']);
            if ($current === null || $current->active_quota_policy !== null) {
                throw new LogicException('Initial shadow installation cannot replace an effective quota.');
            }

            $receipt = [
                'publication_id' => $publication->publicationId,
                'tenant_id' => $publication->tenantId,
                'subscription_id' => $publication->subscriptionId,
                'revision' => $publication->revision,
                'review_digest' => $publication->digest,
                'observed_state' => 'shadow',
                'confirmation_id' => null,
                'quota_document' => $publication->tenantQuotaCandidate(),
            ];
            $receipts = $tenant->table('tenant_entitlement_publication_receipts');
            $existing = (clone $receipts)->lockForUpdate()->first();
            if ($existing === null) {
                $receipts->insert($receipt);
            } else {
                $stored = (array) $existing;
                foreach ($receipt as $key => $value) {
                    if ($key === 'revision' ? (string) ($stored[$key] ?? '') !== (string) $value : $stored[$key] !== $value) {
                        throw new LogicException('An existing tenant receipt conflicts; manual reconciliation is required.');
                    }
                }
                if ((clone $receipts)->where('publication_id', '<>', $publication->publicationId)->lockForUpdate()->first() !== null) {
                    throw new LogicException('Multiple tenant receipts conflict with initial publication.');
                }
            }

            return $publication->acknowledgeTenantInstallation(
                $receipt['publication_id'], $receipt['tenant_id'], $receipt['subscription_id'],
                $receipt['revision'], $receipt['review_digest'], $receipt['quota_document'],
            );
        });
    }
}
