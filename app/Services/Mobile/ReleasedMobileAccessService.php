<?php

namespace App\Services\Mobile;

use App\Enums\EntitlementChannel;
use App\Enums\NativeOperatingMode;
use App\Enums\SubscriptionStatus;
use App\Models\License;
use App\Models\LicenseActivation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Branches\BranchScopeService;
use App\Services\Branches\ReleasedMobileBranchGrant;
use App\Services\DailyClosing\BusinessDateResolver;
use App\Services\Licensing\CentralDeviceQuotaRuntime;
use App\Services\Licensing\CentralDeviceQuotaSubject;
use App\Services\Licensing\CentralDeviceQuotaUnavailable;
use App\Services\Licensing\DatabaseDeviceChallengeStore;
use App\Services\Licensing\DeviceKeyChallenge;
use App\Services\Licensing\DeviceKeyProofVerifier;
use App\Services\Licensing\DeviceProofContext;
use App\Services\Licensing\DevicePublicKey;
use App\Services\Licensing\DeviceQuotaDecision;
use App\Services\Licensing\HostedReleasedLicenseAuthority;
use App\Services\Licensing\LicenseEntitlementClaims;
use App\Services\Licensing\LicenseEntitlementIssuer;
use App\Services\Licensing\LicenseKeyService;
use App\Services\Licensing\NativeModeSessionClaims;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\PublishedLicenseEntitlement;
use App\Services\Licensing\SignedTokenVerifier;
use App\Services\Settings\PharmacySettings;
use App\Services\Subscriptions\DurableTrialHistory;
use App\Services\Subscriptions\EditionTransitionEvidence;
use App\Services\Subscriptions\EntitlementResolver;
use App\Services\Subscriptions\ReleasedPolicyExecutionScope;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use LogicException;

final readonly class ReleasedMobileAccessService
{
    public const ACCESS = 'released_mobile_access';

    public const ONLINE_ACCESS = 'released_mobile_online_access';

    private const REGISTER = 'released_mobile_register_challenge';

    private const REFRESH = 'released_mobile_refresh_challenge';

    public function __construct(
        private HostedReleasedLicenseAuthority $authority,
        private LicenseKeyService $keys,
        private SignedTokenVerifier $tokens,
        private OfflineLeaseSigner $signer,
        private LicenseEntitlementIssuer $issuer,
        private TenantContext $tenancy,
        private PharmacySettings $settings,
        private DurableTrialHistory $trialHistory,
    ) {}

    public function registration(string $licenseKey, string $platform, string $deviceId,
        DevicePublicKey $key, string $email, string $password, ?string $challengeToken = null,
        ?string $signature = null): array
    {
        $this->enabled();
        $candidate = $this->keys->findByPlainText($licenseKey);
        $tenant = $candidate?->subscription?->business?->tenant;
        if (! $tenant instanceof Tenant || ! $candidate instanceof License) {
            throw $this->denied();
        }

        $result = $this->within($tenant, (string) $candidate->subscription_id, (string) $candidate->id,
            (int) $candidate->version, $platform, $deviceId,
            function (PublishedLicenseEntitlement $active, Connection $db) use ($licenseKey, $platform, $deviceId, $key, $email, $password, $challengeToken, $signature, $tenant): array {
                $license = License::query()->lockForUpdate()->find($active->licenseId);
                if ($license === null || ! hash_equals((string) $license->key_hash, hash('sha256', trim($licenseKey)))) {
                    throw $this->denied();
                }
                $user = User::query()->whereRaw('LOWER(email) = ?', [Str::lower(trim($email))])
                    ->where('is_active', true)->lockForUpdate()->first();
                if ($user === null || ! Hash::check($password, $user->password)) {
                    throw $this->denied();
                }
                $activation = LicenseActivation::query()->where('license_id', $active->licenseId)
                    ->where('device_id', $deviceId)->lockForUpdate()->first();
                if ($activation !== null) {
                    $registered = $this->registered($db, $activation, $platform);
                    if ($registered->algorithm !== $key->algorithm || ! hash_equals($registered->fingerprint, $key->fingerprint)) {
                        throw $this->denied();
                    }
                }
                $now = now()->getTimestamp();
                if ($challengeToken === null) {
                    $id = $activation?->id ?? (string) Str::ulid();

                    return $this->challenge($db, $active, $key, 'register_device_key', self::REGISTER,
                        $id, $deviceId, $platform, (int) $user->id, $now);
                }

                $envelope = $this->tokens->verify($challengeToken, purpose: self::REGISTER);
                $id = $envelope['challenge']['activation_id'] ?? null;
                if (! is_string($id) || ! Str::isUlid($id) || ($activation !== null && $activation->id !== $id)) {
                    throw $this->denied();
                }
                $this->consume($db, $active, $key, $envelope, 'register_device_key',
                    $id, $deviceId, $platform, (int) $user->id, (string) $signature, $now);
                if ($active->status === SubscriptionStatus::Trial && config('license_trial_review.enabled') === true
                    && ! $this->trialHistory->allowEvidence($db, $active->tenantId, 'verified_device_reuse', $key->fingerprint, $now)) {
                    return ['trial_review_required' => true];
                }
                if ($activation === null) {
                    $activation = new LicenseActivation([
                        'license_id' => $active->licenseId, 'device_id' => $deviceId, 'platform' => $platform,
                        'activated_at' => now(), 'last_seen_at' => now(), 'session_version' => 1,
                    ]);
                    $activation->id = $id;
                    $activation->save();
                    $db->table('license_device_keys')->insert([
                        'activation_id' => $id, 'algorithm' => $key->algorithm, 'fingerprint' => $key->fingerprint,
                        'public_key' => $key->transportMaterial(), 'registered_at_epoch' => $now,
                    ]);
                }

                // Re-authentication by another user invalidates older sessions
                // for this installation. It does not consume another slot.
                return $this->issue($active, $tenant, $activation, $key, $user, $now, true);
            });
        if (isset($result['trial_review_required'])) {
            throw $this->denied();
        }

        return $result;
    }

    public function refresh(string $token, string $deviceId, ?string $challengeToken = null, ?string $signature = null): array
    {
        $this->enabled();
        $claims = $this->tokens->verify($token, allowExpired: true);
        if (! in_array($claims['purpose'] ?? null, [self::ACCESS, self::ONLINE_ACCESS], true)) {
            throw $this->denied();
        }

        return $this->withSession($claims, $deviceId, function (PublishedLicenseEntitlement $active, Connection $db,
            Tenant $tenant, LicenseActivation $activation, DevicePublicKey $key, User $user) use ($challengeToken, $signature, $token): array {
            $now = now()->getTimestamp();
            $requestDigest = hash('sha256', "darmaltoon.mobile-refresh.v1\0".$token);
            if ($challengeToken === null) {
                return $this->challenge($db, $active, $key, 'refresh_entitlement', self::REFRESH,
                    $activation->id, $activation->device_id, $activation->platform, (int) $user->id, $now,
                    (int) $activation->session_version, $requestDigest);
            }
            $envelope = $this->tokens->verify($challengeToken, purpose: self::REFRESH);
            $this->consume($db, $active, $key, $envelope, 'refresh_entitlement', $activation->id, $activation->device_id,
                $activation->platform, (int) $user->id, (string) $signature, $now, (int) $activation->session_version, $requestDigest);

            return $this->issue($active, $tenant, $activation, $key, $user, $now, false);
        }, refreshOnly: true);
    }

    /** Hosted mobile owner review, not standalone data acquisition. */
    public function migrationReview(string $token, array $input, string $phase): array
    {
        $this->enabled();
        if (config('edition_transition_evidence.mobile_consent_enabled') !== true
            || ! in_array($phase, ['review', 'challenge', 'decision'], true)) {
            throw $this->denied();
        }
        $claims = $this->tokens->verify($token, purpose: self::ACCESS);

        return $this->withSession($claims, (string) ($claims['device_id'] ?? ''),
            function (PublishedLicenseEntitlement $active, Connection $db, Tenant $tenant,
                LicenseActivation $activation, DevicePublicKey $key, User $user) use ($claims, $token, $input, $phase): array {
                $business = $db->table('businesses')->where('tenant_id', $active->tenantId)->lockForUpdate()->first();
                if ($business === null || ! is_string($business->owner_email) || $business->owner_email === ''
                    || Str::lower($user->email) !== Str::lower($business->owner_email)
                    || ! $user->roles()->where('code', 'owner')->where('is_system', true)->exists()) {
                    throw $this->denied();
                }
                $prior = app(ReleasedPolicyExecutionScope::class)->currentPublication(
                    $db, DB::connection('tenant'), $active->tenantId, $active->subscriptionId);
                $stored = $db->table('subscriptions')->where('id', $active->subscriptionId)->lockForUpdate()->value('entitlement_snapshot');
                $proposed = app(EntitlementResolver::class)->resolveSubscription($stored);
                if ($prior === null || $proposed === null || $proposed->toArray()['entitlement_version'] !== $prior->revision + 1) {
                    throw $this->denied();
                }
                $before = $active->policy->toArray();
                $after = $proposed->toArray();
                $changed = false;
                foreach (['edition', 'web', 'desktop', 'mobile', 'desktop_cloud_sync'] as $field) {
                    $changed = $changed || $before[$field] !== $after[$field];
                }
                if (! $changed || ! $before['mobile']) {
                    throw $this->denied();
                }
                $manifest = $input['source_manifest_digest'];
                $scope = EditionTransitionEvidence::digest($prior, $proposed, $manifest);
                $now = now()->getTimestamp();
                if ($now >= min($claims['expires_at'], $active->subscriptionExpiresAt)) {
                    throw $this->denied();
                }
                if ($phase !== 'review') {
                    if (! hash_equals($scope, $input['scope_digest'])) {
                        throw $this->denied();
                    }
                    $digest = hash('sha256', "darmaltoon.mobile-migration-decision.v1\0".$scope."\n".$input['decision']."\n".hash('sha256', $token));
                    if ($phase === 'challenge') {
                        return $this->challenge($db, $active, $key, 'mobile_migration_decision', 'released_mobile_migration_challenge',
                            $activation->id, $activation->device_id, $activation->platform, (int) $user->id, $now,
                            (int) $activation->session_version, $digest);
                    }
                    if (! Hash::check($input['password'], $user->password)) {
                        throw $this->denied();
                    }
                    $envelope = $this->tokens->verify($input['challenge_token'], purpose: 'released_mobile_migration_challenge');
                    $this->consume($db, $active, $key, $envelope, 'mobile_migration_decision', $activation->id,
                        $activation->device_id, $activation->platform, (int) $user->id, $input['signature'], $now,
                        (int) $activation->session_version, $digest);
                    $db->table('edition_transition_customer_decisions')->insert([
                        'id' => (string) Str::ulid(),
                        'tenant_id' => $active->tenantId, 'subscription_id' => $active->subscriptionId,
                        'prior_revision' => $prior->revision, 'proposed_revision' => $prior->revision + 1,
                        'scope_digest' => $scope, 'source_manifest_digest' => $manifest,
                        'owner_user_id' => $user->id, 'consented' => $input['decision'] === 'consent',
                        'recorded_at_epoch' => $now, 'expires_at_epoch' => $now + 86400,
                    ]);
                }
                $latest = $db->table('edition_transition_customer_decisions')
                    ->where('tenant_id', $active->tenantId)->where('subscription_id', $active->subscriptionId)
                    ->where('scope_digest', $scope)->orderByDesc('sequence')->lockForUpdate()->first();
                $status = match (true) {
                    $latest === null => 'missing',
                    ! in_array($latest->consented, [true, 1, '1'], true) => 'withdrawn',
                    (string) $latest->owner_user_id !== (string) $user->id,
                    (int) $latest->recorded_at_epoch > $now, (int) $latest->expires_at_epoch <= $now => 'expired',
                    default => 'consented',
                };

                return [
                    'scope_digest' => $scope, 'source_manifest_digest' => $manifest,
                    'current' => $before, 'proposed' => $after, 'decision_status' => $status,
                    'transfer_authorized' => false, 'publication_authorized' => false,
                ];
            });
    }

    public function authenticate(string $token): MobileAccessContext
    {
        $this->enabled();
        $claims = $this->tokens->verify($token, purpose: self::ACCESS);

        return $this->withSession($claims, (string) ($claims['device_id'] ?? ''),
            function (PublishedLicenseEntitlement $active, Connection $db, Tenant $tenant,
                LicenseActivation $activation, DevicePublicKey $key, User $user): MobileAccessContext {
                $snapshot = $this->snapshot($user);
                $activation->forceFill(['last_seen_at' => now()])->save();

                return new MobileAccessContext($tenant, $activation, (int) $user->id, $snapshot, $snapshot['permissions']);
            });
    }

    /** Keep released authority and tenant locks until the protected write finishes. */
    public function mutate(string $token, Closure $operation): mixed
    {
        $this->enabled();
        $claims = $this->tokens->verify($token, purpose: self::ACCESS);

        return $this->withSession($claims, (string) ($claims['device_id'] ?? ''),
            function (PublishedLicenseEntitlement $active, Connection $db, Tenant $tenant,
                LicenseActivation $activation, DevicePublicKey $key, User $user) use ($claims, $operation): mixed {
                $snapshot = $this->snapshot($user);
                $context = new MobileAccessContext($tenant, $activation, (int) $user->id, $snapshot, $snapshot['permissions']);
                $result = $operation($context);
                if (now()->getTimestamp() >= min($claims['expires_at'], $active->subscriptionExpiresAt)) {
                    throw $this->denied();
                }

                return $result;
            });
    }

    /** Dedicated online-only access. Never use a hybrid bearer or offline lease. */
    public function online(string $token, Closure $operation): mixed
    {
        $this->enabled();
        abort_unless(config('license_released_mobile.online_only_enabled') === true, 404);
        if (MobileLanAuthority::serviceOrigin() !== null) {
            throw $this->denied();
        }
        $claims = $this->tokens->verify($token, purpose: self::ONLINE_ACCESS);

        return $this->withSession($claims, (string) ($claims['device_id'] ?? ''),
            function (PublishedLicenseEntitlement $active, Connection $db, Tenant $tenant,
                LicenseActivation $activation, DevicePublicKey $key, User $user) use ($claims, $operation): mixed {
                if (! $active->policy->usesExplicitModes() || ($claims['native_mode'] ?? null) !== NativeOperatingMode::OnlineOnly->value
                    || now()->getTimestamp() >= min($claims['expires_at'], $active->subscriptionExpiresAt)) {
                    throw $this->denied();
                }
                NativeModeSessionClaims::requireOperation($active->policy, $claims, $activation->platform, 'cloud_operation');
                $snapshot = $this->snapshot($user);
                $result = $operation(new MobileAccessContext($tenant, $activation, (int) $user->id, $snapshot, $snapshot['permissions']));
                if (now()->getTimestamp() >= min($claims['expires_at'], $active->subscriptionExpiresAt)) {
                    throw $this->denied();
                }

                return $result;
            });
    }

    private function withSession(array $claims, string $deviceId, Closure $operation, bool $refreshOnly = false): mixed
    {
        foreach (['tenant_id', 'subscription_id', 'license_id', 'activation_id', 'device_id', 'platform', 'device_key_fingerprint'] as $field) {
            if (! is_string($claims[$field] ?? null) || $claims[$field] === '') {
                throw $this->denied();
            }
        }
        foreach (['license_version', 'entitlement_version', 'user_id', 'session_version', 'issued_at', 'expires_at'] as $field) {
            if (! is_int($claims[$field] ?? null) || $claims[$field] < 1) {
                throw $this->denied();
            }
        }
        if ($claims['device_id'] !== $deviceId || $claims['issued_at'] > now()->getTimestamp()) {
            throw $this->denied();
        }
        $tenant = Tenant::query()->find($claims['tenant_id']);
        if (! $tenant instanceof Tenant) {
            throw $this->denied();
        }

        return $this->within($tenant, $claims['subscription_id'], $claims['license_id'], $claims['license_version'],
            $claims['platform'], $deviceId,
            function (PublishedLicenseEntitlement $active, Connection $db) use ($claims, $tenant, $operation, $refreshOnly): mixed {
                $olderRefreshIdentity = $refreshOnly && $claims['entitlement_version'] < $active->publishedVersion
                    && $claims['issued_at'] <= $active->publishedAt;
                if (! $olderRefreshIdentity && ($claims['entitlement_version'] !== $active->publishedVersion ||
                    $claims['issued_at'] < $active->publishedAt ||
                    $claims['expires_at'] > $active->subscriptionExpiresAt)) {
                    throw $this->denied();
                }
                if ($active->policy->usesExplicitModes()) {
                    // Dedicated token purposes keep online-only access out of
                    // the hybrid synchronization API.
                    $expected = NativeModeSessionClaims::forPolicy($active->policy, $claims['platform']);
                    foreach ($expected as $field => $value) {
                        if (($claims[$field] ?? null) !== $value) {
                            throw $this->denied();
                        }
                    }
                    $purpose = $expected['native_mode'] === NativeOperatingMode::OnlineOnly->value ? self::ONLINE_ACCESS : self::ACCESS;
                    if (($claims['purpose'] ?? null) !== $purpose || ($claims['native_policy'] ?? null) !== $active->policy->toArray()) {
                        throw $this->denied();
                    }
                } elseif (($claims['purpose'] ?? null) !== self::ACCESS || array_key_exists('native_mode', $claims) || array_key_exists('native_policy', $claims) || array_key_exists('policy_schema_version', $claims)) {
                    throw $this->denied();
                }
                $activation = LicenseActivation::query()->where('license_id', $active->licenseId)
                    ->where('device_id', $claims['device_id'])->lockForUpdate()->find($claims['activation_id']);
                if ($activation === null || (int) $activation->session_version !== $claims['session_version']
                    || (int) $activation->current_user_id !== $claims['user_id']) {
                    throw $this->denied();
                }
                $key = $this->registered($db, $activation, $claims['platform']);
                if (! hash_equals($key->fingerprint, $claims['device_key_fingerprint'])) {
                    throw $this->denied();
                }
                $user = User::query()->where('is_active', true)->lockForUpdate()->find($claims['user_id']);
                if ($user === null) {
                    throw $this->denied();
                }

                return $operation($active, $db, $tenant, $activation, $key, $user);
            });
    }

    private function within(Tenant $tenant, string $subscriptionId, string $licenseId, int $version,
        string $platform, string $deviceId, Closure $operation): mixed
    {
        $channel = match ($platform) {
            'android' => EntitlementChannel::Android,
            'ios' => EntitlementChannel::Ios,
            default => throw $this->denied(),
        };
        $previous = $this->tenancy->has() ? $this->tenancy->tenant() : null;
        try {
            $callback = fn () => $this->authority->withCurrent((string) $tenant->id, $subscriptionId, $licenseId, $version,
                function (PublishedLicenseEntitlement $active, CentralDeviceQuotaRuntime $quotas, CentralDeviceQuotaSubject $subject,
                    Connection $db) use ($channel, $platform, $deviceId, $operation): mixed {
                    if ($active->policy->usesExplicitModes()) {
                        $mode = $active->policy->toArray()['mobile_mode'];
                        if ($mode !== NativeOperatingMode::Hybrid->value
                            && ($mode !== NativeOperatingMode::OnlineOnly->value || config('license_released_mobile.online_only_enabled') !== true)) {
                            throw $this->denied();
                        }
                    }
                    if (! $active->policy->allowsChannel($channel)
                        || $quotas->evaluateLocked($db, $subject, $deviceId, $platform, now()->getTimestamp()) !== DeviceQuotaDecision::Allowed) {
                        throw $this->denied();
                    }

                    return $operation($active, $db);
                });

            return $previous?->id === $tenant->id ? $callback() : $this->tenancy->run($tenant, $callback);
        } catch (LogicException|CentralDeviceQuotaUnavailable) {
            throw $this->denied();
        } finally {
            if ($this->tenancy->has() && $this->tenancy->id() !== $previous?->id) {
                $this->tenancy->clear();
            }
            if ($previous !== null && ! $this->tenancy->has()) {
                $this->tenancy->set($previous);
            }
        }
    }

    private function registered(Connection $db, LicenseActivation $activation, string $platform): DevicePublicKey
    {
        $row = $db->table('license_device_keys')->where('activation_id', $activation->id)->lockForUpdate()->first();
        if ($row === null || $activation->revoked_at !== null || $activation->platform !== $platform) {
            throw $this->denied();
        }
        $key = DevicePublicKey::fromTransport($row->algorithm, $row->public_key);
        if (! hash_equals($row->fingerprint, $key->fingerprint)) {
            throw $this->denied();
        }

        return $key;
    }

    private function challenge(Connection $db, PublishedLicenseEntitlement $active, DevicePublicKey $key, string $intent,
        string $purpose, string $id, string $device, string $platform, int $user, int $now, int $session = 0, ?string $requestDigest = null): array
    {
        $proof = DeviceKeyChallenge::issue(new DeviceProofContext($intent, $active->tenantId, $id, $device, $platform, $requestDigest), $key, $now);
        (new DatabaseDeviceChallengeStore($db, 'central'))->recordIssued($proof, $now);

        return [
            'challenge_token' => $this->signer->sign([
                'v' => 1, 'purpose' => $purpose, 'license_id' => $active->licenseId,
                'license_version' => $active->licenseVersion, 'entitlement_version' => $active->publishedVersion,
                'user_id' => $user, 'session_version' => $session,
                'challenge' => json_decode($proof->signingPayload(), true, flags: JSON_THROW_ON_ERROR),
                'issued_at' => $proof->issuedAt, 'expires_at' => $proof->expiresAt,
            ]),
            'signing_payload' => $proof->signingPayload(), 'expires_at' => $proof->expiresAt,
        ];
    }

    private function consume(Connection $db, PublishedLicenseEntitlement $active, DevicePublicKey $key, array $envelope,
        string $intent, string $id, string $device, string $platform, int $user, string $signature, int $now, int $session = 0, ?string $requestDigest = null): void
    {
        foreach (['license_id' => $active->licenseId, 'license_version' => $active->licenseVersion,
            'entitlement_version' => $active->publishedVersion, 'user_id' => $user, 'session_version' => $session] as $field => $expected) {
            if (($envelope[$field] ?? null) !== $expected) {
                throw $this->denied();
            }
        }
        $stored = $envelope['challenge'];
        $context = new DeviceProofContext($intent, $active->tenantId, $id, $device, $platform, $requestDigest);
        $challenge = DeviceKeyChallenge::fromStorage($context, $stored['v'], $stored['challenge_id'], $stored['nonce'],
            $stored['key_algorithm'], $stored['key_fingerprint'], $stored['issued_at'], $stored['expires_at']);
        if (! (new DeviceKeyProofVerifier(new DatabaseDeviceChallengeStore($db, 'central')))
            ->verifyAndConsume($challenge, $context, $key, $signature, $now)) {
            throw $this->denied();
        }
    }

    private function issue(PublishedLicenseEntitlement $active, Tenant $tenant, LicenseActivation $activation,
        DevicePublicKey $key, User $user, int $now, bool $newSession): array
    {
        $version = max(1, (int) $activation->session_version + ($newSession ? 1 : 0));
        // Short online access, independent of the signed offline entitlement.
        $end = min($now + 900, $active->subscriptionExpiresAt);
        $activation->forceFill(['session_version' => $version, 'current_user_id' => $user->id,
            'last_seen_at' => now(), 'session_issued_at' => now(), 'session_expires_at' => now()->setTimestamp($end)])->save();
        $snapshot = $this->snapshot($user);
        $payload = [
            'v' => 1, 'purpose' => self::ACCESS, 'tenant_id' => $active->tenantId,
            'subscription_id' => $active->subscriptionId, 'license_id' => $active->licenseId,
            'license_version' => $active->licenseVersion, 'entitlement_version' => $active->publishedVersion,
            'activation_id' => $activation->id, 'device_id' => $activation->device_id,
            'platform' => $activation->platform, 'device_key_fingerprint' => $key->fingerprint,
            'user_id' => (int) $user->id, 'session_version' => $version, 'issued_at' => $now, 'expires_at' => $end,
            'permissions' => $snapshot['permissions'],
        ];
        $policy = $active->policy->toArray();
        if ($active->policy->usesExplicitModes()) {
            // Sign the complete policy together with the device/user session.
            // A server response's unsigned policy object is not authority.
            $payload = array_replace($payload, NativeModeSessionClaims::forPolicy($active->policy, $activation->platform), [
                'native_policy' => $policy,
            ]);
        }
        $onlineOnly = $active->policy->usesExplicitModes() && $policy['mobile_mode'] === NativeOperatingMode::OnlineOnly->value;
        if ($onlineOnly) {
            $payload['purpose'] = self::ONLINE_ACCESS;
        }
        $offline = null;
        if (! $onlineOnly && $policy['offline_verification_seconds'] > 0) {
            $claims = LicenseEntitlementClaims::forDevice($active, $activation->id, $activation->device_id,
                $activation->platform, $now, $key->fingerprint);
            $token = $this->issuer->issue($claims);
            $offlineEnd = $claims->toArray()['expires_at'];
            $offline = ['token' => $token, 'expires_at' => now()->setTimestamp($offlineEnd)->toIso8601String(),
                'session_token' => $this->signer->sign(array_replace($payload, [
                    'purpose' => 'released_mobile_offline_session',
                    'entitlement_sha256' => hash('sha256', $token), 'expires_at' => $offlineEnd,
                ]))];
        }

        $accessToken = $this->signer->sign($payload);
        $branchAuthority = null;
        if ($offline !== null && config('pharmacy.branch_management.mobile_offline_grants') === true) {
            // Device proof has already been consumed, and current published
            // entitlement, user and tenant locks remain held.
            $scope = app(BranchScopeService::class)->forUser((int) $user->id);
            $grant = app(ReleasedMobileBranchGrant::class)->issue(
                $scope, $accessToken, $offline['token'], $offline['session_token'],
            );
            if ($grant !== null) {
                $branchAuthority = ['scope' => $scope, 'token' => $grant];
            }
        }

        return ['license_protocol' => 2, 'access_token' => $accessToken, 'access_expires_at' => now()->setTimestamp($end)->toIso8601String(),
            'activation_id' => $activation->id, 'device_id' => $activation->device_id, 'policy' => $policy,
            'offline_lease' => $offline, 'tenant_id' => $active->tenantId,
            ...($branchAuthority === null ? [] : ['branch_authority' => $branchAuthority]),
            'tenant' => ['id' => $active->tenantId, 'name' => $tenant->business->pharmacy_name,
                'cloud_base_url' => 'https://darmaltoon.com'],
            'user' => $snapshot, 'inventory_policy' => $this->settings->inventory($tenant),
            'business_date' => app(BusinessDateResolver::class)->resolve($tenant),
            'cashier_shifts_enabled' => $this->settings->cashierShiftsEnabled($tenant),
            'show_available_medicines' => (bool) $this->settings->sales($tenant)['show_available_medicines'],
            'native_walk_in_adjustment_v1' => $branchAuthority !== null && config('pharmacy.branch_management.mobile_operations') === true && config('pharmacy.native_walk_in_adjustment_v1') === true && in_array('pos.sell', $scope['permissions'], true) && in_array('pos.price_override', $scope['permissions'], true),
            'allow_walk_in_total_override' => (bool) $this->settings->sales($tenant)['allow_walk_in_total_override'],
            'native_purchase_return_v1' => $branchAuthority !== null && config('pharmacy.branch_management.mobile_operations') === true && config('pharmacy.branch_management.mobile_extended_transactions') === true && config('pharmacy.native_purchase_return_v1') === true,
            'native_purchase_correction_v1' => $branchAuthority !== null && config('pharmacy.branch_management.mobile_operations') === true && config('pharmacy.branch_management.mobile_extended_transactions') === true && config('pharmacy.native_purchase_correction_v1') === true,
            'native_csv_import_v1' => $branchAuthority !== null && config('pharmacy.branch_management.mobile_operations') === true && config('pharmacy.native_csv_import_v1') === true];
    }

    private function snapshot(User $user): array
    {
        $user->load('roles.permissions');

        return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email,
            'roles' => $user->roles->pluck('code')->unique()->sort()->values()->all(),
            'permissions' => $user->roles->flatMap(fn ($role) => $role->permissions->pluck('code'))->unique()->sort()->values()->all()];
    }

    private function enabled(): void
    {
        abort_unless(config('license_released_mobile.enabled') === true, 404);
    }

    private function denied(): AuthenticationException
    {
        return new AuthenticationException('The released mobile session is not authorized.');
    }
}
