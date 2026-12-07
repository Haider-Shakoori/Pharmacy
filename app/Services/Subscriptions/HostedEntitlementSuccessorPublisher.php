<?php

namespace App\Services\Subscriptions;

use App\Models\PlatformAdmin;
use App\Models\Subscription;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use LogicException;

/**
 * Server-side successor actuator. No route/command is registered by this
 * service. It requires a current platform session and explicit ability.
 */
final readonly class HostedEntitlementSuccessorPublisher
{
    public const ABILITY = 'hosted-rollout.approve-successor';

    public function __construct(
        private DatabaseManager $database,
        private AuthFactory $auth,
        private Gate $gate,
        private HostedReleasedPolicyAuthority $authority,
        private HostedEntitlementSuccessors $successors,
        private ReleasedPolicyExecutionScope $scope,
        private EntitlementResolver $resolver,
        private SubscriptionHealthService $health,
    ) {}

    public function publish(HostedEntitlementPublication $next, string $reviewedPlanDigest): int
    {
        if (config('entitlement_successors.enabled') !== true) {
            throw new AuthorizationException('Successor publication is disabled.');
        }
        $guard = $this->auth->guard('platform');
        $actor = $guard instanceof SessionGuard ? $guard->user() : null;
        $actorId = $actor instanceof PlatformAdmin ? $actor->getAuthIdentifier() : null;
        if (! $actor instanceof PlatformAdmin || $guard->viaRemember() || ! HostedEntitlementSuccessors::isActor($actorId)) {
            throw new AuthorizationException('A signed-in platform administrator is required.');
        }
        if ($next->state !== EntitlementPublicationState::Requested) {
            throw new InvalidArgumentException('Only an exact requested successor can be published.');
        }

        $this->gate->forUser($actor)->authorize(self::ABILITY, [$next, $reviewedPlanDigest]);

        return $this->authority->withReleased($next->tenantId, $next->subscriptionId,
            function (EntitlementPolicy $current, Connection $central, int $releasedAt) use ($next, $reviewedPlanDigest, $actor, $actorId): int {
                $tenant = $this->database->connection('tenant');
                $prior = $this->scope->currentPublication($central, $tenant, $next->tenantId, $next->subscriptionId);
                if ($prior === null || ! HostedEntitlementSuccessors::ready($central, $tenant)) {
                    throw new LogicException('A locked current successor publication is required.');
                }
                $record = $central->table('platform_admins')->where('id', $actorId)->lockForUpdate()->first(['id', 'is_active']);
                if ($record === null || $record->id !== $actorId || ! in_array($record->is_active, [true, 1, '1'], true)) {
                    throw new AuthorizationException('An active platform administrator is required.');
                }
                $this->gate->forUser($actor)->authorize(self::ABILITY, [$next, $reviewedPlanDigest]);

                $same = $central->table(HostedEntitlementSuccessors::CENTRAL)->where('publication_id', $next->publicationId)->lockForUpdate()->first();
                if ($same !== null) {
                    // The current authority has already proved the complete
                    // release chain and exact tenant receipt on this retry.
                    if ($prior->publicationId === $next->publicationId && $prior->digest === $next->digest
                        && $same->plan_digest === $reviewedPlanDigest && $same->policy_document === HostedEntitlementSuccessors::document($next)) {
                        return (int) $same->released_at_epoch;
                    }
                    throw new LogicException('This successor identifier is already reserved.');
                }
                $this->successors->assertTransition($prior, $next);
                $plan = (new HostedRolloutPlanner($next, $prior->digest))->digest();
                if (! hash_equals($plan, $reviewedPlanDigest)) {
                    throw new InvalidArgumentException('The exact successor plan must be approved.');
                }
                $subscription = Subscription::query()->with('license')->lockForUpdate()->find($next->subscriptionId);
                if ($subscription === null || $subscription->getConnection() !== $central
                    || ! $this->health->forSubscription($subscription)->isOperational()) {
                    throw new LogicException('Successor publication requires an operational subscription.');
                }
                $staged = $this->resolver->resolveSubscription($subscription->getRawOriginal('entitlement_snapshot'));
                if ($staged === null || $staged->toArray() !== $next->reviewedPolicy()->toArray()) {
                    throw new InvalidArgumentException('The staged subscription policy no longer matches the review.');
                }
                $impact = app(EntitlementChangePreview::class)->inspectLocked($prior, $staged, $central, $tenant, $this->scope);
                if (! $impact->readyForReview() || $impact->requiresDataMigrationReview) {
                    throw new LogicException('The current usage or migration evidence blocks successor publication.');
                }

                $now = time();
                if ($now < $releasedAt) {
                    throw new LogicException('The release clock cannot move backward.');
                }

                $quota = $next->tenantQuotaCandidate();
                $receipt = [
                    'publication_id' => $next->publicationId,
                    'tenant_id' => $next->tenantId,
                    'subscription_id' => $next->subscriptionId,
                    'revision' => $next->revision,
                    'plan_digest' => $plan,
                    'review_digest' => $next->digest,
                    'quota_document' => $quota,
                ];
                $existing = $tenant->table(HostedEntitlementSuccessors::TENANT)->where('subscription_id', $next->subscriptionId)
                    ->where('revision', $next->revision)->lockForUpdate()->first();
                if ($existing === null) {
                    $tenant->table(HostedEntitlementSuccessors::TENANT)->insert($receipt);
                } else {
                    // A tenant receipt can survive a failed central commit.
                    // Only an exact reviewed retry can complete that release.
                    foreach ($receipt as $name => $expected) {
                        if ((string) $existing->{$name} !== (string) $expected) {
                            throw new LogicException('A conflicting tenant successor receipt exists.');
                        }
                    }
                }

                $central->table(HostedEntitlementSuccessors::CENTRAL)->insert([
                    'publication_id' => $next->publicationId,
                    'tenant_id' => $next->tenantId,
                    'subscription_id' => $next->subscriptionId,
                    'prior_revision' => $prior->revision,
                    'revision' => $next->revision,
                    'prior_digest' => $prior->digest,
                    'review_digest' => $next->digest,
                    'plan_digest' => $plan,
                    'quota_digest' => hash('sha256', $quota),
                    'policy_document' => HostedEntitlementSuccessors::document($next),
                    'approved_by' => $actorId,
                    'approved_at_epoch' => $now,
                    'expires_at_epoch' => $now + 900,
                    'released_by' => $actorId,
                    'released_at_epoch' => $now,
                ]);

                // The tenant transaction commits first while the outer central
                // lock still holds. An orphan tenant receipt cannot grant access.
                return $now;
            }, retrySuccessor: $next);
    }
}
