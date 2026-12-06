<?php

namespace App\Services\Licensing;

use App\Models\Subscription;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Expression;
use LogicException;

/** Same durable lock order as publication and activation. */
final class LicenseMutationLock
{
    public function subscription(Connection $db, string $subscriptionId): Subscription
    {
        if ($db->getName() !== 'central' || $db->transactionLevel() < 1) {
            throw new LogicException('License mutation requires a central transaction.');
        }
        $businessId = $db->table('subscriptions')->where('id', $subscriptionId)->useWritePdo()->value('business_id');
        $business = $db->table('businesses')->where('id', $businessId);
        (clone $business)->update(['id' => new Expression('id')]);
        if ($businessId === null || $business->lockForUpdate()->first(['id']) === null) {
            throw new LogicException('The subscription business is unavailable.');
        }

        return Subscription::query()->where('business_id', $businessId)->lockForUpdate()->findOrFail($subscriptionId);
    }
}
