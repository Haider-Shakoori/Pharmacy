<?php

namespace App\Services\Subscriptions;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use LogicException;

final readonly class HostedRolloutApprovalLedger
{
    public const TABLE = 'hosted_rollout_approvals';

    private const MAX_SECONDS = 86_400;

    public function __construct(private DatabaseManager $database) {}

    /**
     * Server-only adapter: the caller must authenticate the authority and
     * independently verify that it actually approved this exact plan. An
     * authority/reference ID, a staged snapshot, or a request is not approval.
     * An authorization recheck, when supplied, runs under the same central
     * transaction and before candidate locks or writes.
     * This unregistered repository never activates or revokes a publication.
     *
     * @param  (Closure(Connection): void)|null  $recheckAuthority
     */
    public function recordInitial(
        HostedEntitlementPublication $publication,
        HostedRolloutApproval $verifiedApproval,
        string $verifiedAuthorityReference,
        DateTimeImmutable $serverNow,
        ?Closure $recheckAuthority = null,
    ): HostedRolloutApproval {
        $digest = $this->initialDigest($publication);
        if (! $this->isReference($verifiedAuthorityReference) || ! $this->isCurrent($verifiedApproval, $digest, $serverNow)) {
            throw new InvalidArgumentException('Initial rollout requires exact, current, time-bounded approval.');
        }

        $db = $this->central();

        return $db->transaction(function () use ($db, $publication, $verifiedApproval, $verifiedAuthorityReference, $recheckAuthority): HostedRolloutApproval {
            $recheckAuthority?->__invoke($db);
            $this->verifyCandidate($db, $publication, $verifiedApproval->auditReference);
            if ($db->table('hosted_effective_publication_confirmations')->where('subscription_id', $publication->subscriptionId)->lockForUpdate()->first(['subscription_id']) !== null) {
                throw new LogicException('An effective publication already exists for this subscription.');
            }

            $approvals = $db->table(self::TABLE);
            if ((clone $approvals)->where('publication_id', $publication->publicationId)
                ->orWhere('approval_reference_id', $verifiedApproval->auditReference)->lockForUpdate()->first(['publication_id']) !== null) {
                throw new LogicException('Existing approval history cannot be re-recorded or replaced.');
            }

            $approvals->insert([
                'publication_id' => $publication->publicationId,
                'tenant_id' => $publication->tenantId,
                'subscription_id' => $publication->subscriptionId,
                'revision' => $publication->revision,
                'review_digest' => $publication->digest,
                'plan_digest' => $verifiedApproval->planDigest,
                'approval_reference_id' => $verifiedApproval->auditReference,
                'authority_reference_id' => $verifiedAuthorityReference,
                'approved_at_epoch' => $verifiedApproval->approvedAt->getTimestamp(),
                'expires_at_epoch' => $verifiedApproval->expiresAt->getTimestamp(),
            ]);

            return $verifiedApproval;
        }, attempts: 3);
    }

    /**
     * Revalidates the original candidate and staged snapshot under central
     * locks. The result is read evidence only, not an active policy or a grant.
     */
    public function findInitial(
        HostedEntitlementPublication $publication,
        DateTimeImmutable $serverNow,
    ): ?HostedRolloutApproval {
        $db = $this->central();

        return $db->transaction(fn (): ?HostedRolloutApproval => $this->findInitialInTransaction($db, $publication, $serverNow));
    }

    /**
     * Re-read approval within a trusted caller's held central transaction.
     * This is read evidence only; it cannot create an effective entitlement.
     */
    public function findInitialInTransaction(
        Connection $db,
        HostedEntitlementPublication $publication,
        DateTimeImmutable $serverNow,
    ): ?HostedRolloutApproval {
        if ($db !== $this->database->connection('central') || $db->getName() !== 'central' || $db->transactionLevel() !== 1) {
            throw new LogicException('Approval verification requires the outer central transaction.');
        }

        $digest = $this->initialDigest($publication);

        try {
            $candidateReference = $this->verifyCandidate($db, $publication);
            $row = $db->table(self::TABLE)->where('publication_id', $publication->publicationId)->lockForUpdate()->first();
            if ($row === null || $row->tenant_id !== $publication->tenantId
                || $row->subscription_id !== $publication->subscriptionId
                || ! $this->matchesInteger($row->revision, $publication->revision)
                || $row->review_digest !== $publication->digest || $row->approval_reference_id !== $candidateReference
                || ! is_string($row->plan_digest) || ! $this->isReference($row->authority_reference_id)) {
                return null;
            }

            $approval = new HostedRolloutApproval(
                $row->plan_digest,
                $candidateReference,
                $this->storedTime($row->approved_at_epoch),
                $this->storedTime($row->expires_at_epoch),
            );

            return $this->isCurrent($approval, $digest, $serverNow) ? $approval : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function central(): Connection
    {
        $db = $this->database->connection('central');
        if ($db->getName() !== 'central' || $db->transactionLevel() !== 0) {
            throw new LogicException('Approval verification requires a fresh central transaction.');
        }

        return $db;
    }

    private function initialDigest(HostedEntitlementPublication $publication): string
    {
        return (new HostedRolloutPlanner($publication, null))->digest();
    }

    private function verifyCandidate(Connection $db, HostedEntitlementPublication $publication, ?string $approvalReference = null): string
    {
        $business = $db->table('businesses')->where('tenant_id', $publication->tenantId)->lockForUpdate()->first(['id', 'tenant_id']);
        $subscription = $business === null ? null : $db->table('subscriptions')
            ->where('business_id', $business->id)->where('id', $publication->subscriptionId)
            ->lockForUpdate()->first(['id', 'entitlement_snapshot']);
        if ($business === null || $business->tenant_id !== $publication->tenantId
            || $subscription === null || $subscription->id !== $publication->subscriptionId) {
            throw new InvalidArgumentException('Approval does not match the central subscription.');
        }

        $candidate = $db->table('hosted_entitlement_publication_candidates')->where('id', $publication->publicationId)->lockForUpdate()->first();
        if ($candidate === null || $candidate->id !== $publication->publicationId || $candidate->tenant_id !== $publication->tenantId
            || $candidate->subscription_id !== $publication->subscriptionId || ! $this->matchesInteger($candidate->revision, $publication->revision)
            || ! $this->matchesInteger($candidate->prior_active_revision, 0) || $candidate->review_digest !== $publication->digest
            || $candidate->state !== EntitlementPublicationState::Requested->value || ! $this->isReference($candidate->approval_reference_id)
            || ($approvalReference !== null && $candidate->approval_reference_id !== $approvalReference)) {
            throw new InvalidArgumentException('Approval does not match the pending candidate.');
        }

        $resolver = new EntitlementResolver;
        foreach ([$subscription->entitlement_snapshot, $candidate->pending_policy] as $storedPolicy) {
            $policy = $resolver->resolveSubscription($storedPolicy);
            if ($policy === null || ! hash_equals($publication->digest, HostedEntitlementPublication::reviewDigest(
                $publication->publicationId, $publication->tenantId, $publication->subscriptionId, 0, $policy,
            ))) {
                throw new InvalidArgumentException('Approval contract is no longer current.');
            }
        }

        return $candidate->approval_reference_id;
    }

    private function isCurrent(HostedRolloutApproval $approval, string $digest, DateTimeImmutable $now): bool
    {
        return $approval->approvedAt->format('u') === '000000' && $approval->expiresAt->format('u') === '000000'
            && $approval->expiresAt->getTimestamp() - $approval->approvedAt->getTimestamp() <= self::MAX_SECONDS
            && $approval->appliesTo($digest, $now);
    }

    private function storedTime(mixed $value): DateTimeImmutable
    {
        if ((! is_int($value) && ! is_string($value)) || preg_match('/\A[1-9][0-9]{0,11}\z/', (string) $value) !== 1) {
            throw new InvalidArgumentException('Stored approval time is invalid.');
        }

        return new DateTimeImmutable('@'.$value);
    }

    private function matchesInteger(mixed $stored, int $exact): bool
    {
        return (is_int($stored) || is_string($stored)) && (string) $stored === (string) $exact;
    }

    private function isReference(mixed $reference): bool
    {
        return is_string($reference) && preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $reference) === 1;
    }
}
