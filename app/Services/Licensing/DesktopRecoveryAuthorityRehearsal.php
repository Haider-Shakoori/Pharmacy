<?php

namespace App\Services\Licensing;

use App\Models\PlatformAdmin;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Expression;
use LogicException;

/**
 * Unregistered initial authority rehearsal. Records an authorized recovery of
 * the same active Windows installation. No live endpoint is registered.
 */
final readonly class DesktopRecoveryAuthorityRehearsal
{
    public const TABLE = 'desktop_recovery_authority_events';

    public const ABILITY = 'licensing.approve-desktop-recovery';

    public function __construct(
        private DatabaseManager $database,
        private AuthFactory $auth,
        private Gate $gate,
        private SignedTokenVerifier $tokens,
        private DesktopRefreshRecoveryContract $contract,
        private OfflineLeaseSigner $signer,
        private Encrypter $encrypter,
    ) {}

    /** A review reference, not proof that a person approved anything. */
    public static function reviewDigest(string $oldLease, string $denial, string $replacement): string
    {
        return hash('sha256', 'desktop-recovery-review.v1:'.hash('sha256', $oldLease).hash('sha256', $denial).hash('sha256', $replacement));
    }

    public function record(string $oldLease, string $denial, string $replacement, string $device, string $reviewedDigest): string
    {
        $guard = $this->auth->guard('platform');
        $actor = $guard instanceof SessionGuard ? $guard->user() : null;
        $actorId = $actor instanceof PlatformAdmin ? $actor->getAuthIdentifier() : null;
        $digest = self::reviewDigest($oldLease, $denial, $replacement);
        if (! $actor instanceof PlatformAdmin || $guard->viaRemember() || ! $this->isUlid($actorId)
            || ! hash_equals($digest, $reviewedDigest) || ! $this->gate->has(self::ABILITY)) {
            throw new AuthorizationException('An authenticated platform administrator must confirm the exact recovery.');
        }

        $priorDenial = $this->tokens->verify($denial, purpose: DesktopRefreshDenialContract::PURPOSE, allowExpired: true);
        $next = $this->tokens->verify($replacement, purpose: 'offline_lease');
        $scope = [];
        foreach (['tenant_id', 'subscription_id', 'license_id', 'activation_id'] as $key) {
            $value = $priorDenial[$key] ?? null;
            if (! $this->isUlid($value) || ($next[$key] ?? null) !== $value) {
                throw new AuthorizationException('Recovery requires the exact reviewed activation scope.');
            }
            $scope[$key] = $value;
        }

        $db = $this->database->connection('central');
        if ($db->getName() !== 'central' || $db->transactionLevel() !== 0) {
            throw new LogicException('Recovery rehearsal requires a fresh central transaction.');
        }

        return $db->transaction(function () use ($db, $actor, $actorId, $digest, $scope, $oldLease, $denial, $replacement, $device, $priorDenial, $next): string {
            $admin = $db->table('platform_admins')->where('id', $actorId)->lockForUpdate()->first(['id', 'is_active']);
            if ($admin === null || $admin->id !== $actorId || ! in_array($admin->is_active, [true, 1, '1'], true)) {
                throw new AuthorizationException('Recovery requires a current platform administrator.');
            }
            $this->gate->forUser($actor)->authorize(self::ABILITY, [$scope, $digest]);

            $tenant = $db->table('tenants')->where('id', $scope['tenant_id'])->lockForUpdate()->first(['id', 'status']);
            $businesses = $db->table('businesses')->where('tenant_id', $scope['tenant_id']);
            (clone $businesses)->update(['id' => new Expression('id')]);
            $business = $businesses->lockForUpdate()->first(['id', 'tenant_id']);
            $subscription = $business === null ? null : $db->table('subscriptions')->where('id', $scope['subscription_id'])
                ->where('business_id', $business->id)->lockForUpdate()->first(['id', 'status', 'starts_at', 'ends_at']);
            $license = $subscription === null ? null : $db->table('licenses')->where('id', $scope['license_id'])
                ->where('subscription_id', $subscription->id)->lockForUpdate()->first(['id', 'status', 'version', 'revoked_at']);
            $activation = $license === null ? null : $db->table('license_activations')->where('id', $scope['activation_id'])
                ->where('license_id', $license->id)->lockForUpdate()->first(['id', 'device_id', 'platform', 'revoked_at']);
            $clock = now()->toImmutable();
            $endsAt = $subscription?->ends_at === null ? null : new DateTimeImmutable($subscription->ends_at, $clock->getTimezone());
            if ($tenant === null || $tenant->id !== $scope['tenant_id'] || $tenant->status !== 'active'
                || $business === null || $business->tenant_id !== $scope['tenant_id']
                || $subscription === null || $subscription->id !== $scope['subscription_id'] || $subscription->status !== 'active'
                || ($subscription->starts_at !== null && new DateTimeImmutable($subscription->starts_at, $clock->getTimezone()) > $clock)
                || ($endsAt !== null && ($endsAt <= $clock || ! is_int($next['expires_at'] ?? null) || $next['expires_at'] > $endsAt->getTimestamp()))
                || $license === null || $license->id !== $scope['license_id'] || $license->status !== 'active' || $license->revoked_at !== null
                || ! is_int($next['license_version'] ?? null) || (string) $license->version !== (string) $next['license_version']
                || $activation === null || $activation->id !== $scope['activation_id'] || $activation->device_id !== $device
                || $activation->platform !== 'windows' || $activation->revoked_at !== null) {
                throw new LogicException('The exact Windows activation is not currently eligible for recovery.');
            }

            $latest = $db->table(DesktopDenialAuthorityRehearsal::TABLE)->where('activation_id', $scope['activation_id'])
                ->orderByDesc('authority_revision')->lockForUpdate()->first();
            if ($latest === null || $latest->device_id !== $device || $latest->lease_sha256 !== hash('sha256', $oldLease)
                || $latest->reason !== ($priorDenial['reason'] ?? null) || ! is_int($priorDenial['authority_revision'] ?? null)
                || (string) $latest->authority_revision !== (string) $priorDenial['authority_revision']
                || ! is_int($priorDenial['issued_at'] ?? null) || $priorDenial['issued_at'] < (int) $latest->recorded_at_epoch
                || (string) $latest->license_version !== (string) ($priorDenial['license_version'] ?? null)) {
                throw new LogicException('Recovery no longer matches the latest recorded denial.');
            }
            foreach ($scope as $key => $value) {
                if (($latest->{$key} ?? null) !== $value) {
                    throw new LogicException('Recovery scope conflicts with the latest denial.');
                }
            }

            $revision = $priorDenial['authority_revision'];
            if ($revision <= 0 || $revision >= PHP_INT_MAX - 1) {
                throw new LogicException('The recovery authority revision is invalid.');
            }

            $recovery = $db->table(self::TABLE)->where('activation_id', $scope['activation_id']);
            $previous = (clone $recovery)->where('denial_revision', $revision)->lockForUpdate()->first();
            if ($previous !== null) {
                foreach ($scope as $key => $value) {
                    if (($previous->{$key} ?? null) !== $value) {
                        throw new LogicException('The recorded recovery scope conflicts.');
                    }
                }
                if ($previous->authority_reference_id !== $actorId || $previous->review_digest !== $digest
                    || (string) $previous->authority_revision !== (string) ($revision + 1)
                    || (int) $previous->expires_at_epoch <= $clock->getTimestamp()) {
                    throw new LogicException('The exact recorded recovery is no longer available.');
                }

                $token = $this->encrypter->decrypt($previous->encrypted_proof, false);
                if (! is_string($token)) {
                    throw new LogicException('The recorded recovery proof is invalid.');
                }
                $proof = $this->tokens->verify($token, purpose: DesktopRefreshRecoveryContract::PURPOSE);
                foreach ($scope as $key => $value) {
                    if (($proof[$key] ?? null) !== $value) {
                        throw new LogicException('The recorded proof scope conflicts.');
                    }
                }
                if (($proof['device_id'] ?? null) !== $device || ($proof['authority_revision'] ?? null) !== $revision + 1
                    || ($proof['denial_revision'] ?? null) !== $revision || ($proof['denial_sha256'] ?? null) !== hash('sha256', $denial)
                    || ($proof['denied_lease_sha256'] ?? null) !== hash('sha256', $oldLease)
                    || ($proof['replacement_lease_sha256'] ?? null) !== hash('sha256', $replacement)
                    || (string) ($proof['expires_at'] ?? '') !== (string) $previous->expires_at_epoch
                    || (string) ($proof['issued_at'] ?? '') !== (string) $previous->recorded_at_epoch) {
                    throw new LogicException('The recorded proof does not match the authorized recovery.');
                }

                return $token;
            }
            if ($recovery->where('authority_revision', '>', $revision)->lockForUpdate()->first(['authority_revision']) !== null) {
                throw new LogicException('This denial has already been superseded.');
            }

            $claims = $this->contract->payload($oldLease, $denial, $replacement, $device, $revision, $revision + 1, $clock);
            $token = $this->signer->sign($claims);
            // Confirm signer and configured verifier agree before committing a
            // proof that an exact retry must return without re-signing.
            if ($this->tokens->verify($token, purpose: DesktopRefreshRecoveryContract::PURPOSE) !== $claims) {
                throw new LogicException('The signed recovery did not match the authorized claims.');
            }
            $encrypted = $this->encrypter->encrypt($token, false);
            $db->table(self::TABLE)->insert([
                ...$scope,
                'authority_reference_id' => $actorId,
                'review_digest' => $digest,
                'authority_revision' => $revision + 1,
                'denial_revision' => $revision,
                'recorded_at_epoch' => $claims['issued_at'],
                'expires_at_epoch' => $claims['expires_at'],
                'encrypted_proof' => $encrypted,
            ]);

            return $token;
        });
    }

    private function isUlid(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $id) === 1;
    }
}
