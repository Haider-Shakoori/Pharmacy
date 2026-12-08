<?php

namespace App\Services\Mobile;

use App\Enums\LicenseStatus;
use App\Models\License;
use App\Models\LicenseActivation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Licensing\LicenseActivationService;
use App\Services\Licensing\LicenseKeyService;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\SignedTokenVerifier;
use App\Services\Settings\PharmacySettings;
use App\Services\Subscriptions\SubscriptionHealthService;
use App\Services\Subscriptions\TrialProvisioner;
use Carbon\CarbonImmutable;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MobileDeviceRegistrationService
{
    public function __construct(
        private readonly LicenseKeyService $keys,
        private readonly LicenseActivationService $activation,
        private readonly OfflineLeaseSigner $signer,
        private readonly PharmacySettings $settings,
        private readonly TrialProvisioner $trials,
    ) {}

    public function register(
        string $licenseKey,
        string $deviceId,
        string $email,
        string $password,
        ?string $deviceName,
        ?string $appVersion,
        ?string $deviceModel,
        ?string $osVersion,
        ?string $buildNumber,
        string $platform = 'android',
        bool $requireOwner = false,
    ): array {
        $license = $this->keys->findByPlainText($licenseKey);

        if ($license === null) {
            throw ValidationException::withMessages([
                'license_key' => 'The license key is invalid.',
            ]);
        }

        $license->loadMissing('subscription.business.tenant');
        $tenant = $license->subscription?->business?->tenant;

        if (! $tenant instanceof Tenant) {
            throw ValidationException::withMessages([
                'license_key' => 'The license key is invalid.',
            ]);
        }

        $user = $this->authenticate($tenant, $email, $password);

        if ($user === null) {
            throw ValidationException::withMessages([
                'email' => 'The provided pharmacy credentials are invalid.',
            ]);
        }

        if ($requireOwner && (! in_array('owner', $user['roles'] ?? [], true))) {
            throw ValidationException::withMessages(['user' => 'Standalone enrollment requires the AFN pharmacy owner.']);
        }

        return $this->completeRegistration(
            $license,
            $tenant,
            $user,
            $deviceId,
            $deviceName,
            $appVersion,
            $deviceModel,
            $osVersion,
            $buildNumber,
            $platform,
        );
    }

    public function registerTrial(
        Tenant $tenant,
        string $deviceId,
        string $email,
        string $password,
        ?string $deviceName,
        ?string $appVersion,
        ?string $deviceModel,
        ?string $osVersion,
        ?string $buildNumber,
        string $platform = 'android',
    ): array {
        $tenant->refresh()->loadMissing('business.subscription.license');

        if (
            $tenant->business === null
            || Str::lower((string) $tenant->business->owner_email) !== Str::lower(trim($email))
        ) {
            throw ValidationException::withMessages([
                'email' => 'The provided pharmacy credentials are invalid.',
            ]);
        }

        $user = $this->authenticate($tenant, $email, $password);

        if ($user === null) {
            throw ValidationException::withMessages([
                'email' => 'The provided pharmacy credentials are invalid.',
            ]);
        }

        $subscription = $tenant->business->subscription;

        if ($subscription === null) {
            $this->trials->provision($tenant);
            $tenant->refresh()->load('business.subscription.license');
            $subscription = $tenant->business?->subscription;
        }

        if ($subscription === null || $subscription->status->value !== 'trial') {
            throw ValidationException::withMessages([
                'trial' => 'This pharmacy already has a subscription. Register with its license key instead.',
            ]);
        }

        if ($subscription->trial_ends_at === null || ! $subscription->trial_ends_at->isFuture()) {
            throw ValidationException::withMessages([
                'trial' => 'The seven-day trial has expired and cannot be restarted.',
            ]);
        }

        if ($subscription->license === null) {
            $this->keys->ensureForSubscription($subscription);
            $subscription->refresh()->load('license');
        }

        $license = $subscription->license;

        if (! $license instanceof License) {
            throw ValidationException::withMessages([
                'trial' => 'The trial license could not be issued.',
            ]);
        }

        return $this->completeRegistration(
            $license,
            $tenant,
            $user,
            $deviceId,
            $deviceName,
            $appVersion,
            $deviceModel,
            $osVersion,
            $buildNumber,
            $platform,
        );
    }

    /**
     * A signed activation is device enrollment, not a user session.
     * Always verify the current subscription and user password online.
     */
    public function loginActivated(string $proof, string $email, string $password): array
    {
        $claims = app(SignedTokenVerifier::class)->verify($proof, allowExpired: true);
        $purpose = $claims['purpose'] ?? null;
        if (! in_array($purpose, ['offline_lease', 'mobile_access'], true) || (class_exists(MobileLanAuthority::class) && MobileLanAuthority::serviceOrigin() !== null)) {
            throw new AuthenticationException('A mobile activation proof is required.');
        }
        foreach (['activation_id', 'tenant_id', 'device_id'] as $field) {
            if (empty($claims[$field])) {
                throw new AuthenticationException('The saved activation is incomplete.');
            }
        }
        $activation = LicenseActivation::query()->with('license.subscription.plan', 'license.subscription.business.tenant')->find($claims['activation_id']);
        $license = $activation?->license;
        $subscription = $license?->subscription;
        $tenant = $subscription?->business?->tenant;
        if (! $activation || $activation->revoked_at !== null || ! in_array($activation->platform, ['android', 'ios'], true)
            || ! $tenant instanceof Tenant || ! $license || $license->status !== LicenseStatus::Active || $license->revoked_at !== null
            || (string) $activation->device_id !== (string) $claims['device_id']
            || (string) $tenant->id !== (string) $claims['tenant_id']
            || ! app(SubscriptionHealthService::class)->forSubscription($subscription)->isOperational()) {
            throw new AuthenticationException('This activation or subscription is no longer valid. Contact Darmaltoon support.');
        }
        if ($purpose === 'offline_lease' && ((string) ($claims['license_id'] ?? '') !== (string) $license->id
            || (int) ($claims['license_version'] ?? 0) !== (int) $license->version
            || ($claims['platform'] ?? null) !== $activation->platform)) {
            throw new AuthenticationException('The activation proof no longer matches this license.');
        }
        $user = $this->authenticate($tenant, $email, $password);
        if ($user === null || ($purpose === 'mobile_access' && (string) ($claims['user_id'] ?? '') !== (string) $user['id'])) {
            throw ValidationException::withMessages(['email' => 'The provided pharmacy credentials are invalid.']);
        }
        $activation->forceFill(['last_seen_at' => now()])->save();
        $context = new MobileAccessContext(tenant: $tenant, activation: $activation, userId: (int) $user['id'], user: $user, permissions: $user['permissions']);

        return [
            ...app(MobileAccessService::class)->refresh($context),
            'activation_id' => (string) $activation->id,
            'tenant_id' => (string) $tenant->id,
            'tenant' => ['id' => $tenant->id, 'name' => $subscription->business->pharmacy_name,
                'cloud_base_url' => 'https://'.$subscription->business->slug.'.'.config('pharmacy.tenant_domain')],
        ];
    }

    private function authenticate(Tenant $tenant, string $email, string $password): ?array
    {
        return $tenant->run(function () use ($email, $password): ?array {
            $user = User::query()
                ->with('roles.permissions')
                ->whereRaw('LOWER(email) = ?', [Str::lower(trim($email))])
                ->where('is_active', true)
                ->first();

            if ($user === null || ! Hash::check($password, $user->password)) {
                return null;
            }

            $permissions = $user->roles
                ->flatMap(fn ($role) => $role->permissions->pluck('code'))
                ->unique()
                ->sort()
                ->values()
                ->all();

            $roles = $user->roles
                ->pluck('code')
                ->unique()
                ->sort()
                ->values()
                ->all();

            $user->forceFill(['last_login_at' => now()])->save();

            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $roles,
                'permissions' => $permissions,
            ];
        });
    }

    private function completeRegistration(
        License $license,
        Tenant $tenant,
        array $user,
        string $deviceId,
        ?string $deviceName,
        ?string $appVersion,
        ?string $deviceModel,
        ?string $osVersion,
        ?string $buildNumber,
        string $platform,
    ): array {
        $activated = $this->activation->activateLicense(
            $license,
            $deviceId,
            $deviceName,
            $appVersion,
            $deviceModel,
            $osVersion,
            $buildNumber,
            $platform,
        );

        $now = CarbonImmutable::now();
        $expiresAt = CarbonImmutable::parse($activated['lease_expires_at']);

        $accessPayload = [
            'v' => 1,
            'purpose' => 'mobile_access',
            'tenant_id' => $activated['tenant']['id'],
            'activation_id' => $activated['activation_id'],
            'device_id' => $deviceId,
            'platform' => $platform,
            'user_id' => $user['id'],
            'issued_at' => $now->getTimestamp(),
            'expires_at' => $expiresAt->getTimestamp(),
        ];

        return [
            'access_token' => $this->signer->sign($accessPayload),
            'lan_access_token' => app(MobileLanAuthority::class)->issue($accessPayload, $expiresAt),
            'access_expires_at' => $expiresAt->toIso8601String(),
            'activation_id' => $activated['activation_id'],
            'device_id' => $deviceId,
            'tenant' => $activated['tenant'],
            'plan' => $activated['plan'],
            'subscription_health' => $activated['subscription_health'],
            'inventory_policy' => $this->settings->inventory($tenant),
            'offline_lease' => [
                'token' => $activated['lease_token'],
                'expires_at' => $activated['lease_expires_at'],
                'public_key' => (string) config('pharmacy.license.signing_public_key'),
            ],
            'user' => $user,
        ];
    }
}
