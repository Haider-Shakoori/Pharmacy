<?php

namespace App\Services\Licensing;

use App\Enums\EntitlementChannel;
use App\Enums\NativeOperatingMode;
use App\Enums\SubscriptionEdition;
use App\Enums\SubscriptionStatus;
use App\Models\License;
use App\Models\LicenseActivation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Subscriptions\DurableTrialHistory;
use App\Services\Subscriptions\StandaloneMigrationDecisionLedger;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Explicit v2 Windows device activation. Legacy callers remain on their
 * original API. The server issues a short-lived signed challenge and consumes
 * it in the same transaction as device enrollment and entitlement issuance.
 */
final readonly class StandaloneDeviceActivationService
{
    private const CHALLENGE_PURPOSE = 'standalone_device_activation_challenge';

    private const SESSION_CHALLENGE_PURPOSE = 'connected_windows_session_challenge';

    private const OPERATION_CHALLENGE_PURPOSE = 'connected_windows_operation_challenge';

    public const SESSION_PURPOSE = 'connected_windows_session';

    private const REFRESH_PURPOSE = 'standalone_device_refresh_challenge';

    public function __construct(
        private LicenseKeyService $keys,
        private HostedReleasedLicenseAuthority $authority,
        private OfflineLeaseSigner $signer,
        private SignedTokenVerifier $tokens,
        private LicenseEntitlementIssuer $issuer,
        private StandaloneV2Enrollment $enrollment,
        private ActiveLicenseEntitlementVerifier $entitlements,
        private DurableTrialHistory $trialHistory,
        private StandaloneInstallationAllocation $allocations,
    ) {}

    public function challenge(string $licenseKey, string $deviceId, DevicePublicKey $key, string $mode = 'standalone'): array
    {
        return $this->withSubject($licenseKey, $deviceId, $key, $mode, function (License $license, PublishedLicenseEntitlement $active, CentralDeviceQuotaRuntime $quotas, CentralDeviceQuotaSubject $subject, Connection $central, ?object $reservation) use ($deviceId, $key, $mode): array {
            $now = CarbonImmutable::now()->getTimestamp();
            $this->requireCapacity($quotas, $central, $subject, $deviceId, $now);
            $existing = $this->existing($central, $license, $deviceId, $key, $reservation);
            // Single-device reservations are created only after proof; multiple
            // independent installations require pre-approved allocations.
            if ($this->isStandalone($active) && ($active->policy->toArray()['max_windows_devices'] !== 1 || $existing !== null)) {
                $this->allocations->forDevice($central, $active, $deviceId);
            }
            $activationId = $existing?->id ?? (string) Str::ulid();
            $context = new DeviceProofContext('register_device_key', $active->tenantId, $activationId, $deviceId, 'windows');
            $challenge = DeviceKeyChallenge::issue($context, $key, $now);
            (new DatabaseDeviceChallengeStore($central, 'central'))->recordIssued($challenge, $now);

            return [
                'challenge_token' => $this->signer->sign([
                    'v' => 1,
                    'purpose' => self::CHALLENGE_PURPOSE,
                    'activation_mode' => $mode,
                    'license_id' => $active->licenseId,
                    'license_version' => $active->licenseVersion,
                    'windows_key_version' => $reservation === null ? $license->windows_activation_key_version : (int) $reservation->activation_key_version,
                    'allocation_id' => $mode === 'standalone' ? $reservation?->id : null,
                    'connected_grant_id' => $mode === 'connected' ? $reservation?->id : null,
                    'entitlement_version' => $active->publishedVersion,
                    'challenge' => json_decode($challenge->signingPayload(), true, flags: JSON_THROW_ON_ERROR),
                    'issued_at' => $challenge->issuedAt,
                    'expires_at' => $challenge->expiresAt,
                ]),
                'signing_payload' => $challenge->signingPayload(),
                'expires_at' => $challenge->expiresAt,
            ];
        });
    }

    public function activate(string $licenseKey, string $deviceId, DevicePublicKey $key, string $challengeToken, string $signature, string $mode = 'standalone'): array
    {
        $envelope = $this->tokens->verify($challengeToken, purpose: self::CHALLENGE_PURPOSE);

        $result = $this->withSubject($licenseKey, $deviceId, $key, $mode, function (License $license, PublishedLicenseEntitlement $active, CentralDeviceQuotaRuntime $quotas, CentralDeviceQuotaSubject $subject, Connection $central, ?object $reservation) use ($deviceId, $key, $envelope, $signature, $mode): array {
            $now = CarbonImmutable::now()->getTimestamp();
            foreach ([
                'activation_mode' => $mode,
                'license_id' => $active->licenseId,
                'license_version' => $active->licenseVersion,
                'windows_key_version' => $reservation === null ? $license->windows_activation_key_version : (int) $reservation->activation_key_version,
                'allocation_id' => $mode === 'standalone' ? $reservation?->id : null,
                'connected_grant_id' => $mode === 'connected' ? $reservation?->id : null,
                'entitlement_version' => $active->publishedVersion,
            ] as $field => $expected) {
                if (($envelope[$field] ?? null) !== $expected) {
                    throw $this->denied();
                }
            }
            $this->requireCapacity($quotas, $central, $subject, $deviceId, $now);
            $existing = $this->existing($central, $license, $deviceId, $key, $reservation);
            $stored = $envelope['challenge'];
            $activationId = $stored['activation_id'];
            if ($existing !== null && $existing->id !== $activationId) {
                throw $this->denied();
            }
            $context = new DeviceProofContext('register_device_key', $active->tenantId, $activationId, $deviceId, 'windows');
            $challenge = DeviceKeyChallenge::fromStorage(
                $context, $stored['v'], $stored['challenge_id'], $stored['nonce'],
                $stored['key_algorithm'], $stored['key_fingerprint'], $stored['issued_at'], $stored['expires_at'],
            );
            $store = new DatabaseDeviceChallengeStore($central, 'central');
            if (! (new DeviceKeyProofVerifier($store))->verifyAndConsume($challenge, $context, $key, $signature, $now)) {
                throw $this->denied();
            }

            if ($active->status === SubscriptionStatus::Trial && ! $this->trialHistory->allowEvidence(
                $central, $active->tenantId, 'verified_device_reuse', $key->fingerprint, $now,
            )) {
                // Commit the review and consumed challenge, but no activation or key consumption.
                return ['trial_review_required' => true];
            }

            $allocation = $this->isStandalone($active)
                ? $this->allocations->forDevice($central, $active, $deviceId, createSingle: true)
                : null;
            if ($existing === null) {
                $activation = new LicenseActivation([
                    'license_id' => $license->id,
                    'device_id' => $deviceId,
                    'platform' => 'windows',
                    'activated_at' => CarbonImmutable::createFromTimestamp($now),
                    'last_seen_at' => CarbonImmutable::createFromTimestamp($now),
                ]);
                $activation->id = $activationId;
                $activation->save();
                $central->table('license_device_keys')->insert([
                    'activation_id' => $activationId,
                    'algorithm' => $key->algorithm,
                    'fingerprint' => $key->fingerprint,
                    'public_key' => $key->transportMaterial(),
                    'registered_at_epoch' => $now,
                ]);
                if ($reservation !== null) {
                    $table = $mode === 'connected' ? ConnectedWindowsActivationGrant::TABLE : StandaloneInstallationAllocation::TABLE;
                    $updated = $central->table($table)->where('id', $reservation->id)
                        ->whereNull('activation_id')->whereNull('consumed_at_epoch')->update([
                            'activation_id' => $activationId, 'consumed_at_epoch' => $now,
                        ]);
                    if ($updated !== 1) {
                        throw $this->denied();
                    }
                } else {
                    $license->forceFill([
                        'windows_activation_key_consumed_at' => CarbonImmutable::createFromTimestamp($now),
                        'windows_activation_id' => $activationId,
                    ])->save();
                }
            } else {
                $central->table('license_activations')->where('id', $activationId)->update(['last_seen_at' => CarbonImmutable::createFromTimestamp($now)]);
            }

            $claims = LicenseEntitlementClaims::forDevice($active, $activationId, $deviceId, 'windows', $now, $key->fingerprint, $allocation);

            $token = $this->issuer->issue($claims);

            return [
                'activation_id' => $activationId,
                'entitlement_token' => $token,
                'expires_at' => $claims->toArray()['expires_at'],
                ...($this->isStandalone($active) ? $this->enrollment->state($central, $claims, $token, $now) : []),
            ];
        });

        if (isset($result['trial_review_required'])) {
            throw $this->denied();
        }

        return $result;
    }

    public function refreshChallenge(string $entitlementToken, string $deviceId): array
    {
        return $this->withEnrolledDevice($entitlementToken, $deviceId, function (PublishedLicenseEntitlement $active, Connection $central, object $activation, DevicePublicKey $key) use ($entitlementToken, $deviceId): array {
            $now = CarbonImmutable::now()->getTimestamp();
            $context = $this->refreshContext($entitlementToken, $active, $activation, $deviceId);
            $challenge = DeviceKeyChallenge::issue($context, $key, $now);
            (new DatabaseDeviceChallengeStore($central, 'central'))->recordIssued($challenge, $now);

            return [
                'challenge_token' => $this->signer->sign([
                    'v' => 1,
                    'purpose' => self::REFRESH_PURPOSE,
                    'license_id' => $active->licenseId,
                    'license_version' => $active->licenseVersion,
                    'entitlement_version' => $active->publishedVersion,
                    'challenge' => json_decode($challenge->signingPayload(), true, flags: JSON_THROW_ON_ERROR),
                    'issued_at' => $challenge->issuedAt,
                    'expires_at' => $challenge->expiresAt,
                ]),
                'signing_payload' => $challenge->signingPayload(),
                'expires_at' => $challenge->expiresAt,
            ];
        }, allowEntitlementSuccessor: true);
    }

    public function refresh(string $entitlementToken, string $deviceId, string $challengeToken, string $signature): array
    {
        $envelope = $this->tokens->verify($challengeToken, purpose: self::REFRESH_PURPOSE);

        return $this->withEnrolledDevice($entitlementToken, $deviceId, function (PublishedLicenseEntitlement $active, Connection $central, object $activation, DevicePublicKey $key) use ($entitlementToken, $deviceId, $envelope, $signature): array {
            $now = CarbonImmutable::now()->getTimestamp();
            foreach ([
                'license_id' => $active->licenseId,
                'license_version' => $active->licenseVersion,
                'entitlement_version' => $active->publishedVersion,
            ] as $field => $expected) {
                if (($envelope[$field] ?? null) !== $expected) {
                    throw $this->denied();
                }
            }
            $stored = $envelope['challenge'];
            $context = $this->refreshContext($entitlementToken, $active, $activation, $deviceId);
            $challenge = DeviceKeyChallenge::fromStorage(
                $context, $stored['v'], $stored['challenge_id'], $stored['nonce'],
                $stored['key_algorithm'], $stored['key_fingerprint'], $stored['issued_at'], $stored['expires_at'],
            );
            if (! (new DeviceKeyProofVerifier(new DatabaseDeviceChallengeStore($central, 'central')))
                ->verifyAndConsume($challenge, $context, $key, $signature, $now)) {
                throw $this->denied();
            }

            $central->table('license_activations')->where('id', $activation->id)->update(['last_seen_at' => CarbonImmutable::createFromTimestamp($now)]);
            $allocation = $this->isStandalone($active) ? $this->allocations->forDevice($central, $active, $deviceId) : null;
            $claims = LicenseEntitlementClaims::forDevice($active, $activation->id, $deviceId, 'windows', $now, $key->fingerprint, $allocation);

            $token = $this->issuer->issue($claims);
            if ($this->isStandalone($active)) {
                $prior = $this->tokens->verify($entitlementToken, purpose: LicenseEntitlementClaims::PURPOSE, allowExpired: true);
                if ($prior['entitlement_version'] < $active->publishedVersion) {
                    $this->enrollment->rollForward($central, $prior, $claims, $now);
                }
            }

            return [
                'activation_id' => $activation->id,
                'entitlement_token' => $token,
                'expires_at' => $claims->toArray()['expires_at'],
                ...($this->isStandalone($active) ? $this->enrollment->state($central, $claims, $token, $now) : []),
            ];
        }, allowEntitlementSuccessor: true);
    }

    public function confirmSetup(string $entitlementToken, string $deviceId, string $grantId, string $databaseId, string $signature): array
    {
        return $this->withEnrolledDevice($entitlementToken, $deviceId, function (PublishedLicenseEntitlement $active, Connection $central, object $activation, DevicePublicKey $key) use ($entitlementToken, $deviceId, $grantId, $databaseId, $signature): array {
            $now = CarbonImmutable::now()->getTimestamp();
            if (! $this->isStandalone($active)) {
                throw $this->denied();
            }
            $claims = $this->entitlements->verify($entitlementToken, $active, $activation->id, $deviceId, 'windows', $now, $key->fingerprint, $this->allocations->forDevice($central, $active, $deviceId));

            return $this->enrollment->confirm($central, $claims, $entitlementToken, $grantId, $databaseId, $key, $signature, $now);
        });
    }

    /** Explicit metadata-only migration review. No operational records accepted. */
    public function migrationDecision(string $token, string $deviceId, array $input, bool $decide): array
    {
        if (config('edition_transition_evidence.standalone_consent_enabled') !== true) {
            throw $this->denied();
        }

        return $this->withEnrolledDevice($token, $deviceId, function (PublishedLicenseEntitlement $active, Connection $central, object $activation, DevicePublicKey $key) use ($token, $deviceId, $input, $decide): array {
            $now = CarbonImmutable::now()->getTimestamp();
            if (! $this->isStandalone($active)) {
                throw $this->denied();
            }
            $claims = $this->entitlements->verify($token, $active, $activation->id, $deviceId, 'windows', $now, $key->fingerprint, $this->allocations->forDevice($central, $active, $deviceId))->toArray();
            $ledger = app(StandaloneMigrationDecisionLedger::class);

            return $decide
                ? $ledger->decide($central, $active, $claims, $key, $input['database_id'], $input['backup_digest'],
                    $input['source_digest'], $input['challenge_id'], $input['decision'] === 'consent', $input['payload'], $input['signature'], $now)
                : $ledger->issue($central, $active, $claims, $key, $input['database_id'], $input['backup_digest'], $input['source_digest'], $now);
        });
    }

    public function sessionChallenge(string $token, string $deviceId, string $email): array
    {
        return $this->withEnrolledDevice($token, $deviceId, function (PublishedLicenseEntitlement $active, Connection $central, object $activation, DevicePublicKey $key) use ($token, $deviceId, $email): array {
            $now = CarbonImmutable::now()->getTimestamp();
            $this->requireConnectedSessionLease($token, $active, $activation, $deviceId, $key, $now);
            $context = $this->sessionProofContext($token, $active, $activation, $deviceId, $email);
            $challenge = DeviceKeyChallenge::issue($context, $key, $now);
            (new DatabaseDeviceChallengeStore($central, 'central'))->recordIssued($challenge, $now);

            return [
                'challenge_token' => $this->signer->sign([
                    'v' => 1,
                    'purpose' => self::SESSION_CHALLENGE_PURPOSE,
                    'challenge' => json_decode($challenge->signingPayload(), true, flags: JSON_THROW_ON_ERROR),
                    'issued_at' => $challenge->issuedAt,
                    'expires_at' => $challenge->expiresAt,
                ]),
                'signing_payload' => $challenge->signingPayload(),
                'expires_at' => $challenge->expiresAt,
            ];
        });
    }

    public function signIn(string $token, string $deviceId, string $email, string $password, string $challengeToken, string $signature): array
    {
        $envelope = $this->tokens->verify($challengeToken, purpose: self::SESSION_CHALLENGE_PURPOSE);
        $result = $this->withEnrolledDevice($token, $deviceId, function (PublishedLicenseEntitlement $active, Connection $central, object $activation, DevicePublicKey $key) use ($token, $deviceId, $email, $password, $envelope, $signature): array {
            $now = CarbonImmutable::now()->getTimestamp();
            $lease = $this->requireConnectedSessionLease($token, $active, $activation, $deviceId, $key, $now);
            $context = $this->sessionProofContext($token, $active, $activation, $deviceId, $email);
            $stored = $envelope['challenge'];
            $challenge = DeviceKeyChallenge::fromStorage(
                $context, $stored['v'], $stored['challenge_id'], $stored['nonce'],
                $stored['key_algorithm'], $stored['key_fingerprint'], $stored['issued_at'], $stored['expires_at'],
            );
            if (! (new DeviceKeyProofVerifier(new DatabaseDeviceChallengeStore($central, 'central')))
                ->verifyAndConsume($challenge, $context, $key, $signature, $now)) {
                throw $this->denied();
            }

            $user = User::query()->where('is_active', true)
                ->whereRaw('LOWER(email) = ?', [Str::lower(trim($email))])->lockForUpdate()->first();
            if ($user === null || ! Hash::check($password, $user->password)) {
                // Commit the consumed challenge even when the credentials fail.
                return [];
            }

            $user->load('roles.permissions');
            $now = CarbonImmutable::now()->getTimestamp();
            $expiresAt = min($now + 900, $lease->toArray()['expires_at']);
            if ($expiresAt <= $now) {
                return [];
            }

            $sessionVersion = max(1, (int) $activation->session_version) + 1;
            $central->table('license_activations')->where('id', $activation->id)->update([
                'session_version' => $sessionVersion,
                'current_user_id' => $user->id,
                'current_user_name' => $user->name,
                'current_user_email' => $user->email,
                'session_issued_at' => now()->setTimestamp($now),
                'session_expires_at' => now()->setTimestamp($expiresAt),
                'last_session_activity_at' => now()->setTimestamp($now),
                'last_seen_at' => now()->setTimestamp($now),
            ]);

            return [
                'access_token' => $this->signer->sign([
                    'v' => 1,
                    'purpose' => self::SESSION_PURPOSE,
                    ...($active->policy->usesExplicitModes() ? [
                        ...NativeModeSessionClaims::forPolicy($active->policy, 'windows'),
                        'native_policy' => $active->policy->toArray(),
                    ] : []),
                    'tenant_id' => $active->tenantId,
                    'subscription_id' => $active->subscriptionId,
                    'license_id' => $active->licenseId,
                    'license_version' => $active->licenseVersion,
                    'entitlement_version' => $active->publishedVersion,
                    'activation_id' => $activation->id,
                    'device_id' => $deviceId,
                    'device_key_fingerprint' => $key->fingerprint,
                    'session_version' => $sessionVersion,
                    'user_id' => (int) $user->id,
                    'issued_at' => $now,
                    'expires_at' => $expiresAt,
                ]),
                'access_expires_at' => CarbonImmutable::createFromTimestamp($expiresAt)->toIso8601String(),
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'roles' => $user->roles->pluck('code')->unique()->sort()->values()->all(),
                    'permissions' => $user->roles->flatMap(fn ($role) => $role->permissions->pluck('code'))->unique()->sort()->values()->all(),
                ],
            ];
        });

        if ($result === []) {
            throw $this->denied();
        }

        return $result;
    }

    /**
     * Validate a released Windows session under current policy and device locks.
     * This is an identity boundary only: callers must separately authorize the
     * requested branch, operation and payload before any operational access.
     */
    public function withConnectedOperationalSession(string $token, Closure $operation): mixed
    {
        $claims = $this->tokens->verify($token, purpose: self::SESSION_PURPOSE);
        foreach (['tenant_id', 'subscription_id', 'license_id', 'activation_id', 'device_id', 'device_key_fingerprint'] as $field) {
            if (! is_string($claims[$field] ?? null) || $claims[$field] === '') {
                throw $this->denied();
            }
        }
        foreach (['license_version', 'entitlement_version', 'session_version', 'user_id', 'issued_at', 'expires_at'] as $field) {
            if (! is_int($claims[$field] ?? null) || $claims[$field] < 1) {
                throw $this->denied();
            }
        }
        $now = CarbonImmutable::now()->getTimestamp();
        if ($claims['issued_at'] > $now || $claims['expires_at'] - $claims['issued_at'] > 900) {
            throw $this->denied();
        }
        $tenant = Tenant::query()->find($claims['tenant_id']);
        if (! $tenant instanceof Tenant) {
            throw $this->denied();
        }

        $previousTenant = tenancy()->tenant;
        try {
            return $tenant->run(fn () => $this->authority->withCurrent(
                $claims['tenant_id'], $claims['subscription_id'], $claims['license_id'], $claims['license_version'],
                function (PublishedLicenseEntitlement $active, CentralDeviceQuotaRuntime $quotas, CentralDeviceQuotaSubject $subject, Connection $central) use ($claims, $tenant, $operation): mixed {
                    $now = CarbonImmutable::now()->getTimestamp();
                    if ($this->isStandalone($active) || ! $this->allowsWindowsEnrollment($central, $active)
                        || $claims['entitlement_version'] !== $active->publishedVersion
                        || $claims['issued_at'] < $active->publishedAt
                        || $claims['expires_at'] > $active->subscriptionExpiresAt || $claims['expires_at'] <= $now) {
                        throw $this->denied();
                    }
                    if ($active->policy->usesExplicitModes()) {
                        try {
                            NativeModeSessionClaims::requireOperation($active->policy, $claims, 'windows', 'cloud_operation');
                        } catch (InvalidArgumentException) {
                            throw $this->denied();
                        }
                        if (($claims['native_mode'] ?? null) !== NativeOperatingMode::OnlineOnly->value
                            || ($claims['native_policy'] ?? null) !== $active->policy->toArray()) {
                            throw $this->denied();
                        }
                    } elseif (isset($claims['native_mode']) || isset($claims['native_policy']) || isset($claims['policy_schema_version'])) {
                        throw $this->denied();
                    }
                    $this->requireCapacity($quotas, $central, $subject, $claims['device_id'], $now);
                    $activation = LicenseActivation::query()->where('license_id', $active->licenseId)
                        ->where('device_id', $claims['device_id'])->where('platform', 'windows')
                        ->whereNull('revoked_at')->lockForUpdate()->find($claims['activation_id']);
                    if ($activation === null || (int) $activation->session_version !== $claims['session_version']
                        || (int) $activation->current_user_id !== $claims['user_id']
                        || $activation->session_issued_at?->getTimestamp() !== $claims['issued_at']
                        || $activation->session_expires_at?->getTimestamp() !== $claims['expires_at']) {
                        throw $this->denied();
                    }
                    $record = $central->table('license_device_keys')->where('activation_id', $activation->id)->lockForUpdate()->first();
                    if ($record === null) {
                        throw $this->denied();
                    }
                    $key = DevicePublicKey::fromTransport($record->algorithm, $record->public_key);
                    if (! hash_equals($record->fingerprint, $key->fingerprint)
                        || ! hash_equals($key->fingerprint, $claims['device_key_fingerprint'])) {
                        throw $this->denied();
                    }
                    $user = User::query()->where('is_active', true)->lockForUpdate()->find($claims['user_id']);
                    if ($user === null) {
                        throw $this->denied();
                    }
                    $user->load('roles.permissions');

                    $result = $operation($tenant, $activation, $user, $active, $central, $key);
                    if (CarbonImmutable::now()->getTimestamp() >= min($claims['expires_at'], $active->subscriptionExpiresAt)) {
                        throw $this->denied();
                    }

                    return $result;
                },
            ));
        } catch (LogicException|CentralDeviceQuotaUnavailable) {
            throw $this->denied();
        } finally {
            $this->restoreTenant($previousTenant);
        }
    }

    public function connectedPushChallenge(string $token, string $revision, string $bodyDigest): array
    {
        return $this->withConnectedOperationalSession($token, function (Tenant $tenant, LicenseActivation $activation, User $user, PublishedLicenseEntitlement $active, Connection $central, DevicePublicKey $key) use ($token, $revision, $bodyDigest): array {
            $now = CarbonImmutable::now()->getTimestamp();
            $context = $this->connectedPushContext($token, $activation, $active, $revision, $bodyDigest);
            $challenge = DeviceKeyChallenge::issue($context, $key, $now);
            (new DatabaseDeviceChallengeStore($central, 'central'))->recordIssued($challenge, $now);

            return [
                'challenge_token' => $this->signer->sign([
                    'v' => 1,
                    'purpose' => self::OPERATION_CHALLENGE_PURPOSE,
                    'challenge' => json_decode($challenge->signingPayload(), true, flags: JSON_THROW_ON_ERROR),
                    'issued_at' => $challenge->issuedAt,
                    'expires_at' => $challenge->expiresAt,
                ]),
                'signing_payload' => $challenge->signingPayload(),
                'expires_at' => $challenge->expiresAt,
            ];
        });
    }

    public function withProvenConnectedPush(string $token, string $revision, string $bodyDigest, string $challengeToken, string $signature, Closure $operation): mixed
    {
        $envelope = $this->tokens->verify($challengeToken, purpose: self::OPERATION_CHALLENGE_PURPOSE);

        return $this->withConnectedOperationalSession($token, function (Tenant $tenant, LicenseActivation $activation, User $user, PublishedLicenseEntitlement $active, Connection $central, DevicePublicKey $key) use ($token, $revision, $bodyDigest, $envelope, $signature, $operation): mixed {
            $context = $this->connectedPushContext($token, $activation, $active, $revision, $bodyDigest);
            $stored = $envelope['challenge'];
            $challenge = DeviceKeyChallenge::fromStorage(
                $context, $stored['v'], $stored['challenge_id'], $stored['nonce'],
                $stored['key_algorithm'], $stored['key_fingerprint'], $stored['issued_at'], $stored['expires_at'],
            );
            if (! (new DeviceKeyProofVerifier(new DatabaseDeviceChallengeStore($central, 'central')))
                ->verifyAndConsume($challenge, $context, $key, $signature, CarbonImmutable::now()->getTimestamp())) {
                throw $this->denied();
            }

            return $operation($tenant, $activation, $user);
        });
    }

    private function connectedPushContext(string $token, LicenseActivation $activation, PublishedLicenseEntitlement $active, string $revision, string $bodyDigest): DeviceProofContext
    {
        if (preg_match('/\\A[0-9a-f]{64}\\z/', $revision) !== 1 || preg_match('/\\A[0-9a-f]{64}\\z/', $bodyDigest) !== 1) {
            throw $this->denied();
        }
        $digest = hash('sha256', "darmaltoon.connected-push.v1\0".hash('sha256', $token)."\0".$revision."\0".$bodyDigest);

        return new DeviceProofContext('desktop_operation_push', $active->tenantId, $activation->id, $activation->device_id, 'windows', $digest);
    }

    private function sessionProofContext(string $token, PublishedLicenseEntitlement $active, object $activation, string $deviceId, string $email): DeviceProofContext
    {
        $digest = hash('sha256', "darmaltoon.connected-session.v1\0".hash('sha256', $token)."\0".Str::lower(trim($email)));

        return new DeviceProofContext('desktop_session_login', $active->tenantId, $activation->id, $deviceId, 'windows', $digest);
    }

    private function requireConnectedSessionLease(string $token, PublishedLicenseEntitlement $active, object $activation, string $deviceId, DevicePublicKey $key, int $now): LicenseEntitlementClaims
    {
        if ($this->isStandalone($active)) {
            throw $this->denied();
        }

        return $this->entitlements->verify($token, $active, $activation->id, $deviceId, 'windows', $now, $key->fingerprint);
    }

    private function refreshContext(string $token, PublishedLicenseEntitlement $active, object $activation, string $deviceId): DeviceProofContext
    {
        if ($this->isStandalone($active)) {
            $prior = $this->tokens->verify($token, purpose: LicenseEntitlementClaims::PURPOSE, allowExpired: true);
            $digest = $prior['entitlement_version'] === $active->publishedVersion ? null
                : hash('sha256', "darmaltoon.standalone-refresh.v1\0".$token);

            return new DeviceProofContext('refresh_entitlement', $active->tenantId, $activation->id, $deviceId, 'windows', $digest);
        }

        return new DeviceProofContext('refresh_connected_entitlement', $active->tenantId, $activation->id, $deviceId, 'windows',
            hash('sha256', "darmaltoon.connected-refresh.v1\0".$token));
    }

    private function withEnrolledDevice(string $token, string $deviceId, Closure $operation, bool $allowEntitlementSuccessor = false): array
    {
        // Expired entitlements identify a prior installation but never grant
        // operational access. Refresh additionally requires live server state
        // and a new signature from its registered public key.
        $claims = $this->tokens->verify($token, purpose: LicenseEntitlementClaims::PURPOSE, allowExpired: true);
        foreach (['tenant_id', 'subscription_id', 'license_id', 'activation_id', 'device_id'] as $field) {
            if (! is_string($claims[$field] ?? null) || $claims[$field] === '') {
                throw $this->denied();
            }
        }
        if ($claims['device_id'] !== $deviceId || ($claims['platform'] ?? null) !== 'windows'
            || ! is_int($claims['license_version'] ?? null) || ! is_int($claims['entitlement_version'] ?? null)) {
            throw $this->denied();
        }
        $tenant = Tenant::query()->find($claims['tenant_id']);
        if ($tenant === null) {
            throw $this->denied();
        }
        $previousTenant = tenancy()->tenant;
        try {
            return $tenant->run(fn (): array => $this->authority->withCurrent(
                $claims['tenant_id'], $claims['subscription_id'], $claims['license_id'], $claims['license_version'],
                function (PublishedLicenseEntitlement $active, CentralDeviceQuotaRuntime $quotas, CentralDeviceQuotaSubject $subject, Connection $central) use ($claims, $deviceId, $operation, $allowEntitlementSuccessor): array {
                    // An older signed entitlement may identify an enrolled
                    // device only for proof-bound refresh, never to log in.
                    $revision = $claims['entitlement_version'];
                    $canRefreshSuccessor = $allowEntitlementSuccessor
                        && $revision > 0 && $revision < $active->publishedVersion
                        && is_int($claims['issued_at'] ?? null) && $claims['issued_at'] <= $active->publishedAt;
                    if (($revision !== $active->publishedVersion && ! $canRefreshSuccessor)
                        || ! $this->allowsWindowsEnrollment($central, $active)
                        || ($claims['policy']['edition'] ?? null) !== $active->policy->edition->value
                        || ($claims['policy']['desktop_cloud_sync'] ?? null) !== $active->policy->allowsChannel(EntitlementChannel::DesktopCloudSync)) {
                        throw $this->denied();
                    }
                    if ($active->policy->usesExplicitModes()) {
                        $mode = $active->policy->toArray()['desktop_mode'];
                        if (($claims['policy_schema_version'] ?? null) !== 2
                            || ($claims['native_mode'] ?? null) !== $mode
                            || ($claims['policy']['desktop_mode'] ?? null) !== $mode) {
                            throw $this->denied();
                        }
                    } elseif (isset($claims['native_mode']) || isset($claims['policy_schema_version'])) {
                        throw $this->denied();
                    }
                    $this->requireCapacity($quotas, $central, $subject, $deviceId, CarbonImmutable::now()->getTimestamp());
                    $activation = $central->table('license_activations')
                        ->where('id', $claims['activation_id'])->where('license_id', $active->licenseId)
                        ->where('device_id', $deviceId)->where('platform', 'windows')->whereNull('revoked_at')->lockForUpdate()->first();
                    if ($activation === null) {
                        throw $this->denied();
                    }
                    $record = $central->table('license_device_keys')->where('activation_id', $activation->id)->lockForUpdate()->first();
                    if ($record === null) {
                        throw $this->denied();
                    }
                    $key = DevicePublicKey::fromTransport($record->algorithm, $record->public_key);
                    if (! hash_equals($record->fingerprint, $key->fingerprint)
                        || ! is_string($claims['device_key_fingerprint'] ?? null)
                        || ! hash_equals($key->fingerprint, $claims['device_key_fingerprint'])) {
                        throw $this->denied();
                    }

                    $allocation = $this->isStandalone($active) ? $this->allocations->forDevice($central, $active, $deviceId) : null;
                    if (($claims['offline_allocation'] ?? null) !== $allocation) {
                        throw $this->denied();
                    }

                    return $operation($active, $central, $activation, $key);
                },
            ));
        } catch (LogicException|CentralDeviceQuotaUnavailable) {
            throw $this->denied();
        } finally {
            $this->restoreTenant($previousTenant);
        }
    }

    private function withSubject(string $licenseKey, string $deviceId, DevicePublicKey $key, string $mode, Closure $operation): array
    {
        if (! in_array($mode, ['standalone', 'connected'], true)) {
            throw $this->denied();
        }
        $licenseKey = trim($licenseKey);
        $hash = hash('sha256', $licenseKey);
        $isGrant = str_starts_with($licenseKey, ConnectedWindowsActivationGrant::KEY_PREFIX);
        if ($isGrant && ($mode !== 'connected' || ! ConnectedWindowsActivationGrant::enabled())) {
            throw $this->denied();
        }
        $db = DB::connection('central');
        $reserved = $mode === 'standalone' ? $db->table(StandaloneInstallationAllocation::TABLE)
            ->where('activation_key_hash', $hash)->useWritePdo()->first() : null;
        $grant = $isGrant ? $db->table(ConnectedWindowsActivationGrant::TABLE)
            ->where('activation_key_hash', $hash)->useWritePdo()->first() : null;
        if (($reserved !== null && $reserved->device_id !== $deviceId)
            || ($isGrant && ($grant === null || $grant->device_id !== $deviceId))) {
            throw $this->denied();
        }
        $candidate = match (true) {
            $grant !== null => License::query()->find($grant->license_id),
            $reserved !== null => License::query()->where('subscription_id', $reserved->subscription_id)->first(),
            default => $this->keys->findForActivation($licenseKey, 'windows'),
        };
        $subscription = $candidate?->subscription;
        $tenant = $subscription?->business?->tenant;
        if ($candidate === null || ! $tenant instanceof Tenant) {
            throw $this->denied();
        }

        $previousTenant = tenancy()->tenant;
        try {
            return $tenant->run(fn (): array => $this->authority->withCurrent(
                (string) $tenant->id, (string) $subscription->id, (string) $candidate->id, $candidate->version,
                function (PublishedLicenseEntitlement $active, CentralDeviceQuotaRuntime $quotas, CentralDeviceQuotaSubject $subject, Connection $central) use ($hash, $key, $candidate, $operation, $deviceId, $reserved, $grant, $mode): array {
                    $license = License::query()->lockForUpdate()->findOrFail($candidate->id);
                    if (($mode === 'standalone') !== $this->isStandalone($active)
                        || ! $this->allowsWindowsEnrollment($central, $active)) {
                        throw $this->denied();
                    }

                    if ($grant !== null) {
                        $locked = $central->table(ConnectedWindowsActivationGrant::TABLE)
                            ->where('id', $grant->id)->lockForUpdate()->first();
                        if (! ConnectedWindowsActivationGrant::valid(
                            $locked, $active, $deviceId, $key, $hash, CarbonImmutable::now()->getTimestamp(),
                        )) {
                            throw $this->denied();
                        }

                        return $operation($license, $active, $quotas, $subject, $central, $locked);
                    }
                    $reservation = $central->table(StandaloneInstallationAllocation::TABLE)->where('subscription_id', $active->subscriptionId)
                        ->where('device_id', $deviceId)->lockForUpdate()->first();
                    if ($reserved !== null && ($reservation === null || $reservation->id !== $reserved->id)) {
                        throw $this->denied();
                    }
                    $explicit = $reservation !== null && $reservation->activation_key_hash !== null;
                    $expectedHash = $explicit ? $reservation->activation_key_hash : ($license->windows_activation_key_hash ?? $license->key_hash);
                    if (($explicit !== ($reserved !== null)) || (! $explicit && $active->policy->toArray()['max_windows_devices'] !== 1)
                        || ! is_string($expectedHash) || ! hash_equals($expectedHash, $hash)
                        || (! $this->isStandalone($active) && ($reservation !== null || $license->windows_activation_key_hash === null))) {
                        throw $this->denied();
                    }

                    return $operation($license, $active, $quotas, $subject, $central, $explicit ? $reservation : null);
                },
            ));
        } catch (LogicException|CentralDeviceQuotaUnavailable) {
            throw $this->denied();
        } finally {
            $this->restoreTenant($previousTenant);
        }
    }

    private function isStandalone(PublishedLicenseEntitlement $active): bool
    {
        return $active->policy->edition === SubscriptionEdition::DesktopOnly;
    }

    private function allowsWindowsEnrollment(Connection $central, PublishedLicenseEntitlement $active): bool
    {
        if (! $active->policy->allowsChannel(EntitlementChannel::Windows)
            || $active->policy->toArray()['offline_verification_seconds'] === 0) {
            return false;
        }
        if ($active->policy->usesExplicitModes()) {
            $mode = $active->policy->toArray()['desktop_mode'];
            if ($this->isStandalone($active)) {
                return $mode === NativeOperatingMode::StandaloneOffline->value;
            }

            // The connected WPF workspace is server-only. Do not interpret a
            // hybrid entitlement as permission to use that workspace.
            return $mode === NativeOperatingMode::OnlineOnly->value
                && config('license_standalone_activation.explicit_online_mode_enabled') === true
                && config('license_standalone_activation.connected_windows_enabled') === true
                && in_array($active->policy->edition, [SubscriptionEdition::AllInOne, SubscriptionEdition::Custom], true)
                && ! $central->table(StandaloneInstallationAllocation::TABLE)
                    ->where('subscription_id', $active->subscriptionId)->useWritePdo()->exists();
        }
        if ($this->isStandalone($active)) {
            return ! $active->policy->allowsChannel(EntitlementChannel::DesktopCloudSync);
        }

        // No standalone grants or independent allocations in connected mode.
        // withSubject separately requires an individual grant for multi-device enrollment.
        return config('license_standalone_activation.connected_windows_enabled') === true
            && in_array($active->policy->edition, [SubscriptionEdition::AllInOne, SubscriptionEdition::Custom], true)
            && $active->policy->allowsChannel(EntitlementChannel::DesktopCloudSync)
            && ! $central->table(StandaloneInstallationAllocation::TABLE)
                ->where('subscription_id', $active->subscriptionId)->useWritePdo()->exists();
    }

    private function requireCapacity(CentralDeviceQuotaRuntime $quotas, Connection $central, CentralDeviceQuotaSubject $subject, string $deviceId, int $now): void
    {
        if ($quotas->evaluateLocked($central, $subject, $deviceId, 'windows', $now) !== DeviceQuotaDecision::Allowed) {
            throw $this->denied();
        }
    }

    private function existing(Connection $central, License $license, string $deviceId, DevicePublicKey $key, ?object $reservation): ?object
    {
        $device = $central->table('license_activations')->where('license_id', $license->id)
            ->where('device_id', $deviceId)->lockForUpdate()->first();
        $consumed = $reservation === null ? $license->windows_activation_key_consumed_at : $reservation->consumed_at_epoch;
        $assigned = $reservation === null ? $license->windows_activation_id : $reservation->activation_id;
        if ($device === null) {
            if ($consumed !== null || $assigned !== null) {
                throw $this->denied();
            }

            return null;
        }

        // Only a retry by the same enrolled key can use a consumed key.
        // Legacy activations, revoked devices and key replacement require a
        // separately authorized recovery path, never silent re-enrollment.
        $registered = $central->table('license_device_keys')->where('activation_id', $device->id)->lockForUpdate()->first();
        if ($device->platform !== 'windows' || $device->revoked_at !== null
            || $consumed === null || $assigned !== $device->id
            || $registered === null || $registered->algorithm !== $key->algorithm
            || ! hash_equals($registered->fingerprint, $key->fingerprint)
            || $registered->public_key !== $key->transportMaterial()) {
            throw $this->denied();
        }

        return $device;
    }

    private function restoreTenant(?Tenant $previousTenant): void
    {
        // Never retain an activation's tenant context after a failed request.
        if ($previousTenant === null && tenancy()->initialized) {
            tenancy()->end();
        } elseif ($previousTenant !== null && tenancy()->tenant !== $previousTenant) {
            tenancy()->initialize($previousTenant);
        }
    }

    private function denied(): AuthenticationException
    {
        return new AuthenticationException('Standalone device activation is not authorized.');
    }
}
