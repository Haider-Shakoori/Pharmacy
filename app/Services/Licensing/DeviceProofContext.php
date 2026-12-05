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
    ) {
        if (! in_array($intent, ['register_device_key', 'refresh_entitlement'], true)
            || ! in_array($platform, ['windows', 'android', 'ios'], true)) {
            throw new InvalidArgumentException('A supported device proof intent and platform are required.');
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
        ];
    }
}
