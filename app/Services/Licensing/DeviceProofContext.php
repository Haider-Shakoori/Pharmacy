<?php

namespace App\Services\Licensing;

use InvalidArgumentException;

final readonly class DeviceProofContext
{
    public function __construct(
        public string $intent,
        public string $tenantId,
        public string $activationId,
        public string $deviceId,
        public string $platform,
        public ?string $requestDigest = null,
    ) {
        if (! in_array($intent, ['register_device_key', 'refresh_entitlement', 'desktop_session_login', 'refresh_connected_entitlement', 'desktop_operation_push', 'mobile_migration_decision'], true)
            || ! in_array($platform, ['windows', 'android', 'ios'], true)) {
            throw new InvalidArgumentException('A supported device proof intent and platform are required.');
        }

        $windowsScope = in_array($intent, ['desktop_session_login', 'refresh_connected_entitlement', 'desktop_operation_push'], true);
        $leaseRefresh = $intent === 'refresh_entitlement';
        $mobileDecision = $intent === 'mobile_migration_decision';
        if (($windowsScope && ($platform !== 'windows' || $requestDigest === null))
            || ($mobileDecision && (! in_array($platform, ['android', 'ios'], true) || $requestDigest === null))
            || ($requestDigest !== null && ((! $windowsScope && ! $leaseRefresh && ! $mobileDecision) || preg_match('/\A[0-9a-f]{64}\z/', $requestDigest) !== 1))) {
            throw new InvalidArgumentException('The device proof request scope does not match its intent.');
        }

        foreach ([$tenantId, $activationId, $deviceId] as $id) {
            if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $id) !== 1) {
                throw new InvalidArgumentException('A valid device proof identity is required.');
            }
        }
    }

    public function toArray(): array
    {
        return [
            'intent' => $this->intent,
            'tenant_id' => $this->tenantId,
            'activation_id' => $this->activationId,
            'device_id' => $this->deviceId,
            'platform' => $this->platform,
            ...($this->requestDigest === null ? [] : ['request_digest' => $this->requestDigest]),
        ];
    }
}
