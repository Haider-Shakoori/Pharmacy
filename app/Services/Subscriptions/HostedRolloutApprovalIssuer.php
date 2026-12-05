<?php

namespace App\Services\Subscriptions;

use App\Models\PlatformAdmin;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * Dormant approval entry point. No ability, route or command is registered.
 * A future caller must present a deliberate, CSRF-protected confirmation of
 * the displayed plan. Issuance does not publish or activate anything.
 */
final readonly class HostedRolloutApprovalIssuer
{
    public const ABILITY = 'hosted-rollout.approve-initial';

    public function __construct(
        private AuthFactory $auth,
        private Gate $gate,
        private HostedRolloutApprovalLedger $ledger,
    ) {}

    public function approveInitial(
        HostedEntitlementPublication $publication,
        string $reviewedPlanDigest,
        string $candidateApprovalReference,
    ): HostedRolloutApproval {
        $guard = $this->auth->guard('platform');
        $actor = $guard instanceof SessionGuard ? $guard->user() : null;
        $actorId = $actor instanceof PlatformAdmin ? $actor->getAuthIdentifier() : null;
        if (! $actor instanceof PlatformAdmin || $guard->viaRemember()
            || ! is_string($actorId) || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $actorId) !== 1) {
            throw new AuthorizationException('A signed-in platform administrator is required.');
        }

        $planDigest = (new HostedRolloutPlanner($publication, null))->digest();
        if (! hash_equals($planDigest, $reviewedPlanDigest)) {
            throw new InvalidArgumentException('The exact rollout plan must be reviewed.');
        }

        $now = new DateTimeImmutable('@'.time());
        $approval = new HostedRolloutApproval($planDigest, $candidateApprovalReference, $now, $now->modify('+15 minutes'));

        return $this->ledger->recordInitial(
            $publication,
            $approval,
            $actorId,
            $now,
            function (Connection $central) use ($actor, $actorId, $publication, $planDigest): void {
                $record = $central->table('platform_admins')->where('id', $actorId)->lockForUpdate()->first(['id', 'is_active']);
                if ($record === null || $record->id !== $actorId || ! in_array($record->is_active, [true, 1, '1'], true)) {
                    throw new AuthorizationException('An active platform administrator is required.');
                }

                $this->gate->forUser($actor)->authorize(self::ABILITY, [$publication, $planDigest]);
            },
        );
    }
}
