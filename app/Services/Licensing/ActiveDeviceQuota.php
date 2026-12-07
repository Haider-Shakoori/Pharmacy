<?php

namespace App\Services\Licensing;

use InvalidArgumentException;
use JsonException;

/**
 * Dormant policy for devices. Call only with an explicitly activated, central
 * projection read under the entitlement/activation transaction locks.
 */
final readonly class ActiveDeviceQuota
{
    private const FIELDS = [
        'schema_version', 'state', 'entitlement_version',
        'max_windows_devices', 'max_android_devices', 'max_ios_devices',
    ];

    private function __construct(
        public int $entitlementVersion,
        private int $windows,
        private int $android,
        private int $ios,
    ) {}

    public static function fromActiveProjection(?string $json): ?self
    {
        // Only absence of the canonical active projection denotes legacy.
        // The staged subscription snapshot is never an input to this method.
        if ($json === null) {
            return null;
        }

        try {
            $payload = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Malformed active device quota policy.', previous: $exception);
        }

        if (! is_array($payload) || count($payload) !== count(self::FIELDS)
            || array_diff(self::FIELDS, array_keys($payload)) !== []
            || $payload['schema_version'] !== 1 || $payload['state'] !== 'active') {
            throw new InvalidArgumentException('Unsupported active device quota policy.');
        }

        foreach (array_slice(self::FIELDS, 2) as $key) {
            $minimum = $key === 'entitlement_version' ? 1 : 0;
            if (! is_int($payload[$key]) || $payload[$key] < $minimum || $payload[$key] > 2_147_483_647) {
                throw new InvalidArgumentException('Invalid active device quota value.');
            }
        }

        return new self(
            $payload['entitlement_version'],
            $payload['max_windows_devices'],
            $payload['max_android_devices'],
            $payload['max_ios_devices'],
        );
    }

    /**
     * The count is the active occupancy of the REQUESTED platform for the
     * currently locked license. A non-null existing platform denotes an
     * already-known device; active distinguishes renewal from reactivation.
     * This decision never authorizes use/consumption of an activation key.
     */
    public static function decide(
        ?self $policy,
        string $requestedPlatform,
        ?string $existingPlatform,
        bool $existingActive,
        int $activeRequestedPlatformCount,
    ): DeviceQuotaDecision {
        if ($policy === null) {
            return DeviceQuotaDecision::Legacy;
        }

        $limit = $policy->limitFor($requestedPlatform);
        if ($activeRequestedPlatformCount < 0 || ($existingActive && $existingPlatform === null)) {
            throw new InvalidArgumentException('Inconsistent device activation state.');
        }

        if ($existingPlatform !== null) {
            $policy->limitFor($existingPlatform);
            if ($existingPlatform !== $requestedPlatform) {
                return DeviceQuotaDecision::ReassignmentRequired;
            }
        }

        if ($limit === 0) {
            return DeviceQuotaDecision::ChannelDisabled;
        }

        // Existing, active inventory is not revoked by a reduced nonzero cap.
        if ($existingActive) {
            return DeviceQuotaDecision::Allowed;
        }

        return $activeRequestedPlatformCount >= $limit
            ? DeviceQuotaDecision::CapacityReached
            : DeviceQuotaDecision::Allowed;
    }

    private function limitFor(string $platform): int
    {
        return match ($platform) {
            'windows' => $this->windows,
            'android' => $this->android,
            'ios' => $this->ios,
            default => throw new InvalidArgumentException('Unknown device platform.'),
        };
    }
}
