<?php

namespace App\Services\Subscriptions;

use App\Support\Tenancy\TenantContext;
use Illuminate\Database\DatabaseManager;
use LogicException;

/**
 * Unregistered, read-only comparison of separately committed rehearsal holds.
 * This diagnostic result is never an authorization, planner observation or CAS.
 */
final readonly class HostedRolloutHoldReadback
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $context,
    ) {}

    public function compare(HostedEntitlementPublication $publication): HostedRolloutHoldReadbackState
    {
        if (! $this->context->has() || $this->context->id() !== $publication->tenantId) {
            throw new LogicException('Readback requires the exact tenant context.');
        }

        $central = $this->database->connection('central');
        $tenant = $this->database->connection(TenantQuotaGuard::CONNECTION);
        if ($central->getName() !== 'central' || $tenant->getName() !== TenantQuotaGuard::CONNECTION
            || $central === $tenant || $central->transactionLevel() !== 0 || $tenant->transactionLevel() !== 0) {
            throw new LogicException('Readback requires separate fresh connections.');
        }

        $centralHold = $central->table(HostedCentralWriteHoldRehearsal::TABLE)
            ->where('subscription_id', $publication->subscriptionId)->useWritePdo();
        $firstCentral = $centralHold->first();
        $tenantHolds = $tenant->table(HostedTenantWriteHoldRehearsal::TABLE)->orderBy('id')->limit(2)->useWritePdo()->get();
        $lastCentral = $centralHold->first();
        if ((array) $firstCentral !== (array) $lastCentral || $tenantHolds->count() > 1) {
            return HostedRolloutHoldReadbackState::Conflict;
        }

        $tenantHold = $tenantHolds->first();
        $planDigest = (new HostedRolloutPlanner($publication, null))->digest();
        foreach ([$lastCentral, $tenantHold] as $hold) {
            if ($hold !== null && ($hold->tenant_id !== $publication->tenantId || $hold->publication_id !== $publication->publicationId
                || ! is_string($hold->plan_digest) || ! hash_equals($planDigest, $hold->plan_digest))) {
                return HostedRolloutHoldReadbackState::Conflict;
            }
        }
        if (($lastCentral !== null && $lastCentral->subscription_id !== $publication->subscriptionId)
            || ($tenantHold !== null && ((string) $tenantHold->id !== '1' || $lastCentral === null))) {
            return HostedRolloutHoldReadbackState::Conflict;
        }

        return match (true) {
            $lastCentral === null => HostedRolloutHoldReadbackState::NeitherRecorded,
            $tenantHold === null => HostedRolloutHoldReadbackState::CentralOnly,
            default => HostedRolloutHoldReadbackState::BothRecorded,
        };
    }
}
