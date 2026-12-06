<?php

namespace App\Services\Licensing;

use App\Services\Subscriptions\HostedCentralWriteHoldRehearsal;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Expression;
use LogicException;

/**
 * Serializes the legacy issuance path with the initial publication protocol.
 * A released publication must never fall back to a legacy plan-based lease.
 */
final class HostedLegacyActivationGuard
{
    public function allowsLocked(Connection $central, string $subscriptionId): bool
    {
        if ($central->getName() !== 'central' || $central->transactionLevel() < 1) {
            throw new LogicException('Legacy issuance requires a central transaction.');
        }

        $businessId = $central->table('subscriptions')->useWritePdo()
            ->where('id', $subscriptionId)->value('business_id');
        if ($businessId === null) {
            return false;
        }

        // Same durable business -> subscription lock order as the rollout.
        $business = $central->table('businesses')->where('id', $businessId);
        (clone $business)->update(['id' => new Expression('id')]);
        if ($business->lockForUpdate()->first(['id']) === null) {
            return false;
        }

        $subscription = $central->table('subscriptions')->where('id', $subscriptionId)
            ->where('business_id', $businessId)->lockForUpdate()->first(['id']);
        if ($subscription === null) {
            return false;
        }

        $hold = $central->table(HostedCentralWriteHoldRehearsal::TABLE)
            ->where('subscription_id', $subscriptionId)->lockForUpdate()->first(['subscription_id']);
        $confirmation = $central->table('hosted_effective_publication_confirmations')
            ->where('subscription_id', $subscriptionId)->lockForUpdate()->first(['subscription_id']);

        // A staged snapshot alone does not replace an existing legacy contract.
        // Once either durable transition marker exists, only the future
        // released-policy issuance path may authorize new entitlements.
        return $hold === null && $confirmation === null;
    }
}
