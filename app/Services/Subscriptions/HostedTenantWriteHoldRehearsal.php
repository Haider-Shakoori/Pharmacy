<?php

namespace App\Services\Subscriptions;

use App\Support\Tenancy\TenantContext;
use Closure;
use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use LogicException;

/**
 * Unregistered tenant-only rehearsal. A coordination reservation is not a hold.
 * Every rehearsed mutation must go through this boundary on the same database.
 */
final readonly class HostedTenantWriteHoldRehearsal
{
    public const TABLE = 'tenant_entitlement_rehearsal_holds';

    public function __construct(
        private TenantContext $context,
        private DatabaseManager $database,
    ) {}

    /**
     * Test a deliberate local hold after reading the expected reservation back.
     * This never grants rights, advances policy or releases a hold.
     */
    public function hold(HostedTenantFenceReceipt $expected, DateTimeImmutable $serverNow): void
    {
        [$db, $tenantId] = $this->freshTenant();

        $db->transaction(function () use ($db, $tenantId, $expected, $serverNow): void {
            $policy = $this->lockQuotaMutex($db);
            $reservation = $db->table('tenant_entitlement_rollout_fences')->where('id', 1)->lockForUpdate()->first();
            if ($reservation === null || $reservation->tenant_id !== $tenantId
                || $reservation->publication_id !== $expected->publicationId
                || $expected->reservedEpoch !== 1 || (string) $reservation->epoch !== '1'
                || $expected->observedCentralEpoch < 1 || (string) $reservation->central_epoch !== (string) $expected->observedCentralEpoch
                || $reservation->plan_digest !== $expected->planDigest) {
                throw new LogicException('The local reservation does not match the requested rehearsal hold.');
            }

            $approved = DateTimeImmutable::createFromFormat('U.u', (string) $reservation->approved_utc);
            $expires = DateTimeImmutable::createFromFormat('U.u', (string) $reservation->expires_utc);
            if ($approved === false || $expires === false || $approved > $serverNow || $serverNow >= $expires) {
                throw new LogicException('The stored rehearsal approval is not current.');
            }

            $shadow = $db->table('tenant_entitlement_publication_receipts')
                ->where('publication_id', $expected->publicationId)->lockForUpdate()->first();
            if ($policy !== null || $shadow === null || $shadow->publication_id !== $expected->publicationId
                || $shadow->tenant_id !== $tenantId || $shadow->subscription_id !== $reservation->subscription_id
                || (string) $shadow->revision !== (string) $reservation->revision || $shadow->review_digest !== $reservation->review_digest
                || $shadow->observed_state !== 'shadow' || $shadow->confirmation_id !== null
                || ! is_string($shadow->quota_document) || ! is_string($reservation->quota_digest)
                || ! hash_equals($reservation->quota_digest, hash('sha256', $shadow->quota_document))
                || $db->table('tenant_entitlement_publication_receipts')->where('publication_id', '<>', $expected->publicationId)
                    ->lockForUpdate()->first(['publication_id']) !== null) {
                throw new LogicException('The staged tenant policy changed after reservation.');
            }

            $holds = $db->table(self::TABLE);
            $existing = (clone $holds)->lockForUpdate()->first();
            if ($existing !== null) {
                if ((string) $existing->id !== '1' || $existing->tenant_id !== $tenantId
                    || $existing->publication_id !== $expected->publicationId
                    || $existing->plan_digest !== $expected->planDigest) {
                    throw new LogicException('A different rehearsal hold is already recorded.');
                }

                return;
            }

            $holds->insert([
                'id' => 1,
                'tenant_id' => $tenantId,
                'publication_id' => $expected->publicationId,
                'plan_digest' => $expected->planDigest,
            ]);
        });
    }

    /**
     * The mutation must not commit, switch tenants or use another connection.
     * Reads stay available. Only an exact stored release reopens writes.
     *
     * @template T
     *
     * @param  Closure(Connection): T  $mutation
     * @return T
     */
    public function write(Closure $mutation): mixed
    {
        [$db, $tenantId] = $this->freshTenant();

        return $db->transaction(function () use ($db, $tenantId, $mutation): mixed {
            $current = $this->lockQuotaMutex($db);
            $hold = $db->table(self::TABLE)->lockForUpdate()->first();
            if ($hold !== null && $this->hasExactRelease($db, $hold, $tenantId, $current) === false) {
                throw new LogicException('Protected rehearsal writes are blocked while the rollout is held.');
            }

            $result = $mutation($db);
            if ($db->transactionLevel() !== 1 || ! $this->context->has() || $this->context->id() !== $tenantId) {
                throw new LogicException('The mutation changed its transaction or tenant scope.');
            }

            return $result;
        });
    }

    /**
     * Advance only the held tenant projection. This is not a released policy
     * or a central confirmation. The caller must not route it to a live tenant
     * until all operational writes use the protected rollout boundary.
     */
    public function promoteInitial(
        HostedCentralWriteHoldRehearsal $central,
        HostedEntitlementPublication $publication,
        DateTimeImmutable $serverNow,
    ): string {
        [$db, $tenantId] = $this->freshTenant();
        if ($tenantId !== $publication->tenantId || $publication->priorActiveRevision !== 0
            || $publication->state !== EntitlementPublicationState::Requested) {
            throw new LogicException('Promotion requires the matching initial publication.');
        }

        return $central->withCurrentInitialHold($publication, $serverNow, function (HostedRolloutApproval $approval) use ($db, $tenantId, $publication): string {
            return $db->transaction(function () use ($db, $tenantId, $publication, $approval): string {
                [$current, $receipt, $quota] = $this->lockHeldProjection($db, $tenantId, $publication, $approval);
                $receipts = $db->table('tenant_entitlement_publication_receipts');

                if ($receipt->observed_state === 'effective'
                    && TenantActiveQuotaPolicy::fromStorage($current) == TenantActiveQuotaPolicy::fromStorage($quota)
                    && is_string($receipt->confirmation_id)
                    && preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $receipt->confirmation_id) === 1) {
                    return $receipt->confirmation_id;
                }

                if ($receipt->observed_state !== 'shadow' || $receipt->confirmation_id !== null || $current !== null) {
                    throw new LogicException('Promotion must not overwrite an existing tenant policy.');
                }

                $confirmation = (string) Str::ulid();
                $writtenPolicy = $db->table(TenantQuotaGuard::TABLE)->where('id', 1)->whereNull('active_quota_policy')
                    ->update(['active_quota_policy' => $quota]);
                $writtenReceipt = $receipts->where('publication_id', $publication->publicationId)->where('observed_state', 'shadow')
                    ->whereNull('confirmation_id')->update(['observed_state' => 'effective', 'confirmation_id' => $confirmation]);
                if ($writtenPolicy !== 1 || $writtenReceipt !== 1) {
                    throw new LogicException('The tenant projection changed during promotion.');
                }

                return $confirmation;
            });
        });
    }

    /**
     * Record the authoritative acknowledgement of the exact held tenant
     * projection, without releasing either store for protected operations.
     */
    public function confirmInitial(
        HostedCentralWriteHoldRehearsal $central,
        HostedEntitlementPublication $publication,
        DateTimeImmutable $serverNow,
    ): string {
        [$db, $tenantId] = $this->freshTenant();
        if ($tenantId !== $publication->tenantId || $publication->priorActiveRevision !== 0
            || $publication->state !== EntitlementPublicationState::Requested) {
            throw new LogicException('Confirmation requires the exact initial publication.');
        }

        return $central->withCurrentInitialHold(
            $publication,
            $serverNow,
            function (HostedRolloutApproval $approval, Connection $centralDb, ?object $previous) use ($db, $tenantId, $publication): string {
                return $db->transaction(function () use ($approval, $centralDb, $previous, $db, $tenantId, $publication): string {
                    [$current, $receipt, $quota] = $this->lockHeldProjection($db, $tenantId, $publication, $approval);
                    $confirmation = $receipt->confirmation_id;
                    if ($receipt->observed_state !== 'effective'
                        || TenantActiveQuotaPolicy::fromStorage($current) != TenantActiveQuotaPolicy::fromStorage($quota)
                        || ! is_string($confirmation) || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $confirmation) !== 1) {
                        throw new LogicException('The held tenant policy was not durably promoted.');
                    }

                    $identity = $this->confirmationIdentity($publication, $confirmation);
                    $policy = $publication->reviewedPolicy()->toArray();
                    if ($previous !== null) {
                        $this->requireMatchingConfirmation($previous, $identity, $policy);

                        return $confirmation;
                    }

                    $centralDb->table('hosted_effective_publication_confirmations')->insert($identity + [
                        'effective_policy' => json_encode($policy, JSON_THROW_ON_ERROR),
                    ]);

                    return $confirmation;
                });
            },
            allowExistingConfirmation: true,
        );
    }

    /** Release only this rehearsal's tenant writers after exact central acknowledgement. */
    public function releaseTenantInitial(
        HostedCentralWriteHoldRehearsal $central,
        HostedEntitlementPublication $publication,
        DateTimeImmutable $serverNow,
    ): string {
        return $this->releaseInitial($central, $publication, $serverNow, tenantFirst: true);
    }

    /** Release central rehearsal writers only after the tenant release is committed. */
    public function releaseCentralInitial(
        HostedCentralWriteHoldRehearsal $central,
        HostedEntitlementPublication $publication,
        DateTimeImmutable $serverNow,
    ): string {
        return $this->releaseInitial($central, $publication, $serverNow, tenantFirst: false);
    }

    private function releaseInitial(
        HostedCentralWriteHoldRehearsal $central,
        HostedEntitlementPublication $publication,
        DateTimeImmutable $serverNow,
        bool $tenantFirst,
    ): string {
        [$tenant, $tenantId] = $this->freshTenant();
        if ($tenantId !== $publication->tenantId || $publication->priorActiveRevision !== 0
            || $publication->state !== EntitlementPublicationState::Requested) {
            throw new LogicException('Release requires the exact initial publication.');
        }

        return $central->withCurrentInitialHold(
            $publication,
            $serverNow,
            function (HostedRolloutApproval $approval, Connection $centralDb, ?object $confirmation) use ($tenant, $tenantId, $publication, $tenantFirst, $serverNow): string {
                if ($confirmation === null) {
                    throw new LogicException('Release requires a committed Platform confirmation.');
                }

                return $tenant->transaction(function () use ($tenant, $tenantId, $publication, $tenantFirst, $approval, $centralDb, $confirmation, $serverNow): string {
                    [$current, $receipt, $quota] = $this->lockHeldProjection($tenant, $tenantId, $publication, $approval);
                    $release = $receipt->confirmation_id;
                    if ($receipt->observed_state !== 'effective' || ! is_string($release)
                        || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $release) !== 1
                        || TenantActiveQuotaPolicy::fromStorage($current) != TenantActiveQuotaPolicy::fromStorage($quota)) {
                        throw new LogicException('Release requires a committed matching tenant projection.');
                    }

                    $this->requireMatchingConfirmation(
                        $confirmation, $this->confirmationIdentity($publication, $release), $publication->reviewedPolicy()->toArray(),
                    );
                    $hold = $tenant->table(self::TABLE)->where('id', 1);
                    $tenantRelease = (clone $hold)->lockForUpdate()->value('released_confirmation_id');
                    if ($tenantFirst) {
                        if ($tenantRelease !== null && $tenantRelease !== $release) {
                            throw new LogicException('The recorded tenant release conflicts.');
                        }
                        if ($tenantRelease === null
                            && $hold->whereNull('released_confirmation_id')->update(['released_confirmation_id' => $release]) !== 1) {
                            throw new LogicException('The tenant hold changed during release.');
                        }

                        return $release;
                    }

                    if ($tenantRelease !== $release) {
                        throw new LogicException('Central writers must wait for the exact recorded tenant release.');
                    }
                    $centralHold = $centralDb->table(HostedCentralWriteHoldRehearsal::TABLE)->where('subscription_id', $publication->subscriptionId);
                    $centralRecord = (clone $centralHold)->lockForUpdate()->first();
                    $centralRelease = $centralRecord?->released_confirmation_id;
                    $releasedAt = $centralRecord?->released_at_epoch;
                    if ($centralRecord === null || ($centralRelease !== null && $centralRelease !== $release)
                        || ($centralRelease === null && $releasedAt !== null)
                        || ($centralRelease !== null && ($releasedAt === null
                            || (int) $releasedAt < $approval->approvedAt->getTimestamp()
                            || (int) $releasedAt >= $approval->expiresAt->getTimestamp()
                            || (int) $releasedAt > $serverNow->getTimestamp()))) {
                        throw new LogicException('The recorded central release conflicts.');
                    }
                    if ($centralRelease === null
                        && $centralHold->whereNull('released_confirmation_id')->whereNull('released_at_epoch')->update([
                            'released_confirmation_id' => $release,
                            'released_at_epoch' => $serverNow->getTimestamp(),
                        ]) !== 1) {
                        throw new LogicException('The central hold changed during release.');
                    }

                    return $release;
                });
            },
            allowExistingConfirmation: true,
        );
    }

    private function confirmationIdentity(HostedEntitlementPublication $publication, string $confirmation): array
    {
        return [
            'subscription_id' => $publication->subscriptionId,
            'tenant_id' => $publication->tenantId,
            'publication_id' => $publication->publicationId,
            'confirmation_id' => $confirmation,
            'prior_active_revision' => $publication->priorActiveRevision,
            'revision' => $publication->revision,
            'review_digest' => $publication->digest,
        ];
    }

    private function requireMatchingConfirmation(object $previous, array $identity, array $policy): void
    {
        foreach ($identity as $key => $expected) {
            $actual = $previous->{$key};
            if (is_int($expected) ? (string) $actual !== (string) $expected : $actual !== $expected) {
                throw new LogicException('The Platform confirmation does not match the held tenant projection.');
            }
        }
        $existing = (new EntitlementResolver)->resolveSubscription($previous->effective_policy);
        if ($existing === null || $existing->toArray() !== $policy) {
            throw new LogicException('The confirmed policy does not match the held tenant policy.');
        }
    }

    private function hasExactRelease(Connection $db, object $hold, string $tenantId, ?string $current): bool
    {
        $release = $hold->released_confirmation_id ?? null;
        if (! is_string($release) || $hold->tenant_id !== $tenantId || $current === null
            || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $release) !== 1) {
            return false;
        }

        $receipt = $db->table('tenant_entitlement_publication_receipts')->where('publication_id', $hold->publication_id)->lockForUpdate()->first();
        $reservation = $db->table('tenant_entitlement_rollout_fences')->where('id', 1)->lockForUpdate()->first();
        if ($receipt === null || $reservation === null || $receipt->tenant_id !== $tenantId
            || $receipt->publication_id !== $hold->publication_id || $receipt->confirmation_id !== $release
            || $receipt->observed_state !== 'effective' || $reservation->tenant_id !== $tenantId
            || $reservation->publication_id !== $hold->publication_id || $reservation->plan_digest !== $hold->plan_digest
            || $reservation->subscription_id !== $receipt->subscription_id || $reservation->review_digest !== $receipt->review_digest
            || (string) $reservation->revision !== (string) $receipt->revision
            || ! hash_equals($reservation->quota_digest, hash('sha256', $receipt->quota_document))) {
            return false;
        }

        return TenantActiveQuotaPolicy::fromStorage($current) == TenantActiveQuotaPolicy::fromStorage($receipt->quota_document);
    }

    /** @return array{?string, object, string} */
    private function lockHeldProjection(Connection $db, string $tenantId, HostedEntitlementPublication $publication, HostedRolloutApproval $approval): array
    {
        $current = $this->lockQuotaMutex($db);
        $reservation = $this->lockOnly($db->table('tenant_entitlement_rollout_fences'));
        $hold = $this->lockOnly($db->table(self::TABLE));
        $receipt = $this->lockOnly($db->table('tenant_entitlement_publication_receipts'));
        $quota = $publication->tenantQuotaCandidate();
        foreach ([$reservation, $hold, $receipt] as $row) {
            if ($row->tenant_id !== $tenantId || $row->publication_id !== $publication->publicationId) {
                throw new LogicException('The exact tenant hold, reservation and receipt are required.');
            }
        }

        if ((string) $reservation->id !== '1' || (string) $reservation->epoch !== '1'
            || (string) $reservation->central_epoch !== '1' || (string) $hold->id !== '1'
            || $reservation->plan_digest !== $approval->planDigest || $hold->plan_digest !== $approval->planDigest
            || $reservation->approval_reference_id !== $approval->auditReference
            || $reservation->approved_utc !== $approval->approvedAt->format('U.u')
            || $reservation->expires_utc !== $approval->expiresAt->format('U.u')
            || ! hash_equals($reservation->quota_digest, hash('sha256', $quota))) {
            throw new LogicException('The held tenant reservation must match the current approval.');
        }

        foreach ([$reservation, $receipt] as $row) {
            if ($row->subscription_id !== $publication->subscriptionId || (string) $row->revision !== (string) $publication->revision
                || $row->review_digest !== $publication->digest) {
                throw new LogicException('The tenant publication version changed.');
            }
        }

        if ($receipt->quota_document !== $quota) {
            throw new LogicException('The held tenant quota document changed.');
        }

        return [$current, $receipt, $quota];
    }

    private function lockOnly(Builder $query): object
    {
        $rows = $query->limit(2)->lockForUpdate()->get();
        if ($rows->count() !== 1) {
            throw new LogicException('The held tenant state is missing or ambiguous.');
        }

        return $rows->first();
    }

    /** @return array{Connection, string} */
    private function freshTenant(): array
    {
        if (! $this->context->has()) {
            throw new LogicException('A selected tenant is required for the rehearsal.');
        }
        $tenantId = $this->context->id();
        $db = $this->database->connection(TenantQuotaGuard::CONNECTION);
        if ($db->getName() !== TenantQuotaGuard::CONNECTION || $db->transactionLevel() !== 0
            || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $tenantId) !== 1) {
            throw new LogicException('The rehearsal requires a fresh tenant transaction.');
        }

        return [$db, $tenantId];
    }

    private function lockQuotaMutex(Connection $db): ?string
    {
        $mutex = $db->table(TenantQuotaGuard::TABLE)->where('id', 1);
        (clone $mutex)->update(['id' => 1]);
        $row = $mutex->lockForUpdate()->first(['active_quota_policy']);
        if ($row === null) {
            throw new LogicException('The tenant quota mutex has not been initialized.');
        }

        return $row->active_quota_policy;
    }
}
