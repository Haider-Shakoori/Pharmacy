<?php

namespace App\Services\Branches;

use App\Enums\LicenseStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\License;
use App\Models\LicenseActivation;
use App\Models\Subscription;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\SignedTokenVerifier;
use App\Services\Subscriptions\SubscriptionHealthService;
use App\Services\Sync\SyncAccessContext;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;

final readonly class DesktopBranchOfflineGrant
{
    public const PURPOSE = 'desktop_branch_offline';

    public const MAX_LIFETIME_SECONDS = 900;

    public function __construct(
        private BranchScopeService $scopes,
        private SignedTokenVerifier $tokens,
        private OfflineLeaseSigner $signer,
        private SubscriptionHealthService $health,
        private TenantContext $context,
    ) {}

    /** Branch metadata only. This grant is never a desktop API bearer. */
    public function issue(SyncAccessContext $session, string $accessToken, string $activationLease): array
    {
        if (config('pharmacy.branch_management.desktop_offline_grants') !== true) {
            throw $this->denied();
        }
        $access = $this->tokens->verify($accessToken, purpose: 'desktop_access');
        $lease = $this->tokens->verify($activationLease, purpose: 'offline_lease');
        $tenantId = (string) $session->tenant->getKey();
        $activationId = (string) $session->activation->getKey();
        $deviceId = (string) $session->activation->device_id;

        foreach ([$access, $lease] as $token) {
            if (($token['tenant_id'] ?? null) !== $tenantId || ($token['activation_id'] ?? null) !== $activationId
                || ($token['device_id'] ?? null) !== $deviceId) {
                throw $this->denied();
            }
        }
        if (($lease['platform'] ?? null) !== 'windows' || ($access['user_id'] ?? null) !== $session->userId
            || ! is_int($access['session_version'] ?? null) || ! is_int($lease['license_version'] ?? null)
            || ! is_string($lease['license_id'] ?? null) || ! is_string($lease['subscription_id'] ?? null)) {
            throw $this->denied();
        }

        return DB::connection('central')->transaction(function () use ($session, $tenantId, $activationId, $deviceId, $lease, $access, $accessToken, $activationLease): array {
            $business = Business::query()->where('tenant_id', $tenantId)->lockForUpdate()->first();
            if ($business === null || ! (bool) ($business->desktop_cloud_sync_enabled ?? true)) {
                throw $this->denied();
            }
            $subscription = Subscription::query()->where('business_id', $business->id)->lockForUpdate()->find($lease['subscription_id']);
            $license = $subscription === null ? null : License::query()->where('subscription_id', $subscription->id)->lockForUpdate()->find($lease['license_id']);
            if ($license === null || $license->status !== LicenseStatus::Active || $license->revoked_at !== null
                || (int) $license->version !== $lease['license_version']) {
                throw $this->denied();
            }
            $activation = LicenseActivation::query()->where('license_id', $license->id)->lockForUpdate()->find($activationId);
            if ($activation === null || $activation->revoked_at !== null || $activation->platform !== 'windows'
                || $activation->device_id !== $deviceId || $activation->current_user_id === null
                || (int) $activation->current_user_id !== $session->userId
                || $activation->session_version !== $access['session_version']
                || $activation->session_issued_at?->getTimestamp() !== (int) $access['issued_at']
                || ! $this->health->forSubscription($subscription)->isOperational()) {
                throw $this->denied();
            }

            return $this->context->run($session->tenant, fn (): array => DB::connection('tenant')->transaction(
                function () use ($session, $tenantId, $activationId, $deviceId, $subscription, $license, $activation, $lease, $access, $accessToken, $activationLease): array {
                    $scope = $this->scopes->forUser($session->userId);
                    if (! in_array($scope['mode'], ['all', 'assigned'], true) || $scope['branch_ids'] === [] || $scope['location_ids'] === []) {
                        return $scope;
                    }
                    $issued = now()->getTimestamp();
                    $subscriptionEnd = $subscription->status === SubscriptionStatus::Trial ? $subscription->trial_ends_at : $subscription->ends_at;
                    $expires = min($issued + self::MAX_LIFETIME_SECONDS, (int) $lease['expires_at'], (int) $access['expires_at'],
                        $subscriptionEnd?->getTimestamp() ?? PHP_INT_MAX, $activation->session_expires_at?->getTimestamp() ?? 0);
                    if ($expires <= $issued) {
                        throw $this->denied();
                    }
                    $token = $this->signer->sign([
                        'v' => 1,
                        'purpose' => self::PURPOSE,
                        'schema_version' => 1,
                        'tenant_id' => $tenantId,
                        'user_id' => (string) $session->userId,
                        'license_id' => $license->id,
                        'license_version' => (int) $license->version,
                        'subscription_id' => $subscription->id,
                        'activation_id' => $activationId,
                        'device_id' => $deviceId,
                        'platform' => 'windows',
                        'session_version' => $activation->session_version,
                        'mode' => $scope['mode'],
                        'branch_ids' => $scope['branch_ids'],
                        'location_ids' => $scope['location_ids'],
                        'permissions' => $scope['permissions'],
                        'revision' => $scope['revision'],
                        'locations' => array_map(static fn (array $location): array => [
                            'id' => $location['id'], 'branch_id' => $location['branch_id'],
                        ], $scope['locations']),
                        'issued_at' => $issued,
                        'expires_at' => $expires,
                        'session_sha256' => hash('sha256', $accessToken),
                        'activation_lease_sha256' => hash('sha256', $activationLease),
                    ]);
                    if (strlen($token) > (int) config('pharmacy.security.max_signed_token_bytes', 8192)) {
                        return $scope;
                    }

                    return array_replace($scope, ['offline_authorized' => true, 'offline_grant' => $token]);
                },
            ));
        });
    }

    private function denied(): AuthenticationException
    {
        return new AuthenticationException('A current desktop session and matching Windows activation lease are required.');
    }
}
