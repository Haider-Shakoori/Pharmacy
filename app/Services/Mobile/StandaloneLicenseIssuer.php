<?php

namespace App\Services\Mobile;

use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\SignedTokenVerifier;
use Illuminate\Validation\ValidationException;

final class StandaloneLicenseIssuer
{
    public function __construct(
        private readonly MobileDeviceRegistrationService $registration,
        private readonly SignedTokenVerifier $verifier,
        private readonly OfflineLeaseSigner $signer,
    ) {}

    public function issue(string $licenseKey, string $deviceId, string $email, string $password, string $platform): string
    {
        // Uses the ordinary license validation, activation cap, user password
        // and lease lifetime. No new signing key or unlimited offline grant.
        $registered = $this->registration->register($licenseKey, $deviceId, $email, $password, 'Standalone mobile', null, null, null, null, $platform, requireOwner: true);
        $lease = $this->verifier->verify($registered['offline_lease']['token'], 'offline_lease');
        $access = $this->verifier->verify($registered['access_token'], 'mobile_access');
        $user = $registered['user'];
        if ((string) $lease['tenant_id'] !== (string) $access['tenant_id'] ||
            (string) $lease['activation_id'] !== (string) $access['activation_id'] ||
            (string) $lease['device_id'] !== $deviceId ||
            (string) $access['user_id'] !== (string) $user['id'] ||
            ($registered['tenant']['currency'] ?? null) !== 'AFN' ||
            ! in_array('owner', $user['roles'] ?? [], true)) {
            throw ValidationException::withMessages(['user' => 'Standalone offline enrollment requires the AFN pharmacy owner and a valid mobile license.']);
        }

        return $this->signer->sign([
            ...$lease,
            'purpose' => 'mobile_standalone',
            'tenant_name' => $registered['tenant']['name'],
            'user_id' => (string) $user['id'],
            'user_name' => $user['name'],
            'user_email' => $user['email'],
            'permissions' => array_values($user['permissions']),
        ]);
    }
}
