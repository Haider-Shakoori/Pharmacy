<?php

namespace App\Services\Licensing;

use App\Enums\EntitlementChannel;
use App\Enums\NativeOperatingMode;
use App\Services\Subscriptions\EntitlementPolicy;
use InvalidArgumentException;

/**
 * Claim fragment for the future mode-aware device session signer.
 * Accept only an independently authenticated, revision-bound policy.
 * No signing, publication, activation or permission grant occurs here.
 */
final class NativeModeSessionClaims
{
    public static function forPolicy(EntitlementPolicy $policy, string $platform): array
    {
        $channel = EntitlementChannel::tryFrom($platform);
        if (! $policy->usesExplicitModes() || ! in_array($channel, [EntitlementChannel::Windows, EntitlementChannel::Android, EntitlementChannel::Ios], true) || ! $policy->allowsChannel($channel)) {
            throw new InvalidArgumentException('Explicit native device channel authority is required.');
        }

        $document = $policy->toArray();
        $mode = NativeOperatingMode::from($document[$platform === 'windows' ? 'desktop_mode' : 'mobile_mode']);
        if ($mode === NativeOperatingMode::Disabled) {
            throw new InvalidArgumentException('The native device channel is disabled.');
        }

        return [
            'policy_schema_version' => EntitlementPolicy::MODE_SCHEMA_VERSION,
            'entitlement_version' => $document['entitlement_version'],
            'platform' => $platform,
            'native_mode' => $mode->value,
        ];
    }

    public static function requireOperation(EntitlementPolicy $policy, array $verifiedSession, string $platform, string $operation): void
    {
        foreach (self::forPolicy($policy, $platform) as $key => $expected) {
            if (($verifiedSession[$key] ?? null) !== $expected) {
                throw new InvalidArgumentException('The session does not match the native operating policy.');
            }
        }

        $mode = NativeOperatingMode::from($verifiedSession['native_mode']);
        $allowed = match ($operation) {
            'license_verification' => true,
            'local_transaction' => $mode->allowsLocalTransactions(),
            'cloud_operation' => $mode->allowsCloudOperations(),
            'synchronization' => $mode === NativeOperatingMode::Hybrid,
            default => false,
        };
        if (! $allowed) {
            throw new InvalidArgumentException('The operating mode does not authorize this operation.');
        }
    }
}
