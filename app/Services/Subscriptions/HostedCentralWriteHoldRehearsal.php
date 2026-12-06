<?php

namespace App\Services\Subscriptions;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Expression;
use LogicException;

/**
 * Unregistered synthetic rehearsal. Reservations do not block writes.
 * Guarded central mutations and hold installation share the same locks.
 */
final readonly class HostedCentralWriteHoldRehearsal
{
    public const TABLE = 'hosted_central_rehearsal_holds';

    public function __construct(
        private DatabaseManager $database,
        private HostedRolloutApprovalLedger $ledger,
    ) {}

    public function hold(
        HostedEntitlementPublication $publication,
        HostedCentralRolloutReservationReceipt $expected,
        DateTimeImmutable $serverNow,
    ): void {
        $db = $this->freshCentral();
        $db->transaction(function () use ($db, $publication, $expected, $serverNow): void {
            $this->lockScope($db, $publication->tenantId, $publication->subscriptionId);
            $approval = $this->ledger->findInitialInTransaction($db, $publication, $serverNow);
            $reservation = $db->table('hosted_central_rollout_reservations')->where('subscription_id', $publication->subscriptionId)
                ->lockForUpdate()->first();
            if ($approval === null || $reservation === null || $expected->epoch !== 1
                || $expected->publicationId !== $publication->publicationId || $expected->publicationDigest !== $publication->digest
                || $reservation->subscription_id !== $publication->subscriptionId || $reservation->tenant_id !== $publication->tenantId
                || $reservation->publication_id !== $publication->publicationId || $reservation->review_digest !== $publication->digest
                || (string) $reservation->epoch !== '1' || $reservation->plan_digest !== $approval->planDigest
                || $reservation->approval_reference_id !== $approval->auditReference) {
                throw new LogicException('A current central approval and exact reservation are required.');
            }
            if ($db->table('hosted_effective_publication_confirmations')->where('subscription_id', $publication->subscriptionId)
                ->lockForUpdate()->first(['subscription_id']) !== null) {
                throw new LogicException('An effective publication already exists.');
            }

            $holds = $db->table(self::TABLE)->where('subscription_id', $publication->subscriptionId);
            $previous = $holds->lockForUpdate()->first();
            $record = [
                'subscription_id' => $publication->subscriptionId,
                'tenant_id' => $publication->tenantId,
                'publication_id' => $publication->publicationId,
                'plan_digest' => $approval->planDigest,
            ];
            if ($previous === null) {
                $db->table(self::TABLE)->insert($record);

                return;
            }

            foreach ($record as $key => $value) {
                if (($previous->{$key} ?? null) !== $value) {
                    throw new LogicException('A conflicting central hold must be reconciled.');
                }
            }
        });
    }

    /**
     * The trusted callback can write only within the locked subscription scope
     * on the supplied connection. It must not manage its own transactions.
     *
     * @template T
     *
     * @param  Closure(Connection): T  $mutation
     * @return T
     */
    public function write(string $tenantId, string $subscriptionId, Closure $mutation): mixed
    {
        $db = $this->freshCentral();

        return $db->transaction(function () use ($db, $tenantId, $subscriptionId, $mutation): mixed {
            $this->lockScope($db, $tenantId, $subscriptionId);
            $hold = $db->table(self::TABLE)->where('subscription_id', $subscriptionId)->lockForUpdate()->first();
            if ($hold !== null && $this->hasExactRelease($db, $hold, $tenantId, $subscriptionId) === false) {
                throw new LogicException('Protected central writes are blocked while the rollout is held.');
            }

            $result = $mutation($db);
            if ($db->transactionLevel() !== 1) {
                throw new LogicException('The protected mutation changed its transaction scope.');
            }

            return $result;
        });
    }

    /**
     * Advance the rehearsal while the central hold and approval remain locked.
     * Confirming never releases either hold.
     *
     * @param  Closure(HostedRolloutApproval, Connection, ?object): string  $advance
     */
    public function withCurrentInitialHold(
        HostedEntitlementPublication $publication,
        DateTimeImmutable $serverNow,
        Closure $advance,
        bool $allowExistingConfirmation = false,
    ): string {
        $db = $this->freshCentral();

        return $db->transaction(function () use ($db, $publication, $serverNow, $advance, $allowExistingConfirmation): string {
            $this->lockScope($db, $publication->tenantId, $publication->subscriptionId);
            $approval = $this->ledger->findInitialInTransaction($db, $publication, $serverNow);
            $scope = [
                'subscription_id' => $publication->subscriptionId,
                'tenant_id' => $publication->tenantId,
                'publication_id' => $publication->publicationId,
            ];
            $hold = $db->table(self::TABLE)->where('subscription_id', $publication->subscriptionId)->lockForUpdate()->first();
            $reservation = $db->table('hosted_central_rollout_reservations')->where('subscription_id', $publication->subscriptionId)
                ->lockForUpdate()->first();
            foreach ($scope as $key => $value) {
                if (($hold->{$key} ?? null) !== $value || ($reservation->{$key} ?? null) !== $value) {
                    throw new LogicException('The exact central hold and reservation must remain in place.');
                }
            }

            $confirmation = $db->table('hosted_effective_publication_confirmations')->where('subscription_id', $publication->subscriptionId)
                ->lockForUpdate()->first();
            if ($approval === null || $hold->plan_digest !== $approval->planDigest
                || $reservation->plan_digest !== $approval->planDigest || (string) $reservation->epoch !== '1'
                || $reservation->review_digest !== $publication->digest
                || $reservation->approval_reference_id !== $approval->auditReference
                || ($confirmation !== null && $allowExistingConfirmation === false)) {
                throw new LogicException('A current, held initial approval is required for tenant promotion.');
            }

            return $advance($approval, $db, $confirmation);
        });
    }

    private function hasExactRelease(Connection $db, object $hold, string $tenantId, string $subscriptionId): bool
    {
        $release = $hold->released_confirmation_id ?? null;
        if (! is_string($release) || $hold->tenant_id !== $tenantId
            || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $release) !== 1) {
            return false;
        }

        $confirmation = $db->table('hosted_effective_publication_confirmations')->where('subscription_id', $subscriptionId)
            ->lockForUpdate()->first();
        $reservation = $db->table('hosted_central_rollout_reservations')->where('subscription_id', $subscriptionId)
            ->lockForUpdate()->first(['tenant_id', 'publication_id', 'plan_digest', 'review_digest']);
        if ($reservation === null || $confirmation === null) {
            return false;
        }

        if ($confirmation->tenant_id !== $tenantId || $confirmation->publication_id !== $hold->publication_id
            || $confirmation->confirmation_id !== $release || $reservation->tenant_id !== $tenantId
            || $reservation->publication_id !== $hold->publication_id || $reservation->plan_digest !== $hold->plan_digest
            || $reservation->review_digest !== $confirmation->review_digest || (string) $confirmation->prior_active_revision !== '0') {
            return false;
        }

        $policy = (new EntitlementResolver)->resolveSubscription($confirmation->effective_policy);

        return $policy !== null && (string) $policy->toArray()['entitlement_version'] === (string) $confirmation->revision
            && hash_equals($reservation->review_digest, HostedEntitlementPublication::reviewDigest(
                $confirmation->publication_id, $tenantId, $subscriptionId, 0, $policy,
            ));
    }

    private function freshCentral(): Connection
    {
        $db = $this->database->connection('central');
        if ($db->getName() !== 'central' || $db->transactionLevel() !== 0) {
            throw new LogicException('The rehearsal requires a fresh central transaction.');
        }

        return $db;
    }

    private function lockScope(Connection $db, string $tenantId, string $subscriptionId): void
    {
        foreach ([$tenantId, $subscriptionId] as $id) {
            if (preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $id) !== 1) {
                throw new LogicException('The protected central write requires an exact subscription scope.');
            }
        }
        $businesses = $db->table('businesses')->where('tenant_id', $tenantId);
        // Acquire a durable SQLite writer lock as well as the InnoDB row lock.
        (clone $businesses)->update(['id' => new Expression('id')]);
        $business = $businesses->lockForUpdate()->first(['id', 'tenant_id']);
        $subscription = $business === null ? null : $db->table('subscriptions')->where('business_id', $business->id)
            ->where('id', $subscriptionId)->lockForUpdate()->first(['id']);

        if ($business === null || $business->tenant_id !== $tenantId || $subscription === null || $subscription->id !== $subscriptionId) {
            throw new LogicException('The protected central write requires an exact subscription scope.');
        }
    }
}
