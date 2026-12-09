<?php

namespace App\Services\Subscriptions;

use App\Enums\EntitlementChannel;
use App\Enums\NativeOperatingMode;
use App\Enums\SubscriptionEdition;
use InvalidArgumentException;

/**
 * An explicitly versioned contract, not an authorization decision.
 * Subscription validity and signed proof are evaluated by separate layers.
 */
final readonly class EntitlementPolicy
{
    public const SCHEMA_VERSION = 1;

    public const MODE_SCHEMA_VERSION = 2;

    private const KEYS = [
        'schema_version', 'entitlement_version', 'edition', 'web', 'desktop', 'mobile',
        'desktop_cloud_sync', 'max_active_users', 'max_branches', 'max_windows_devices',
        'max_lan_terminals', 'max_android_devices', 'max_ios_devices',
        'offline_verification_seconds', 'features',
    ];

    private function __construct(
        public SubscriptionEdition $edition,
        private array $claims,
    ) {}

    public static function fromArray(array $claims): self
    {
        $version = $claims['schema_version'] ?? null;
        $keys = $version === self::MODE_SCHEMA_VERSION
            ? [...self::KEYS, 'desktop_mode', 'mobile_mode']
            : self::KEYS;
        if (array_diff($keys, array_keys($claims)) !== [] || array_diff(array_keys($claims), $keys) !== []) {
            throw new InvalidArgumentException('Unexpected or missing entitlement fields.');
        }

        if (! in_array($version, [self::SCHEMA_VERSION, self::MODE_SCHEMA_VERSION], true)) {
            throw new InvalidArgumentException('Unsupported entitlement schema version.');
        }

        $edition = is_string($claims['edition']) ? SubscriptionEdition::tryFrom($claims['edition']) : null;
        if ($edition === null) {
            throw new InvalidArgumentException('Unknown subscription edition.');
        }

        foreach (['web', 'desktop', 'mobile', 'desktop_cloud_sync'] as $key) {
            if (! is_bool($claims[$key])) {
                throw new InvalidArgumentException("Entitlement field {$key} must be boolean.");
            }
        }

        foreach ($edition->fixedChannels() ?? [] as $key => $value) {
            if ($version === self::MODE_SCHEMA_VERSION && $key === 'desktop_cloud_sync') {
                continue;
            }
            if ($claims[$key] !== $value) {
                throw new InvalidArgumentException("Entitlement field {$key} conflicts with the selected edition.");
            }
        }

        if (! $claims['web'] && ! $claims['desktop'] && ! $claims['mobile']) {
            throw new InvalidArgumentException('At least one application channel is required.');
        }
        if ($claims['desktop_cloud_sync'] && (! $claims['desktop'] || (! $claims['web'] && ! $claims['mobile']))) {
            throw new InvalidArgumentException('Desktop cloud sync requires Desktop and a cloud application.');
        }

        foreach ([
            'entitlement_version', 'max_active_users', 'max_branches', 'max_windows_devices',
            'max_lan_terminals', 'max_android_devices', 'max_ios_devices', 'offline_verification_seconds',
        ] as $key) {
            $min = in_array($key, ['entitlement_version', 'max_active_users'], true) ? 1 : 0;
            if (! is_int($claims[$key]) || $claims[$key] < $min || $claims[$key] > 2_147_483_647) {
                throw new InvalidArgumentException("Entitlement field {$key} must be an integer in its supported range.");
            }
        }

        if ($claims['desktop'] !== ($claims['max_windows_devices'] > 0) || (! $claims['desktop'] && $claims['max_lan_terminals'] !== 0)) {
            throw new InvalidArgumentException('Windows and LAN allowances must match desktop access.');
        }
        if ($claims['mobile'] !== ($claims['max_android_devices'] > 0 || $claims['max_ios_devices'] > 0)) {
            throw new InvalidArgumentException('Android and iOS allowances must match mobile access.');
        }
        if ($edition === SubscriptionEdition::AllInOne && ($claims['max_android_devices'] === 0 || $claims['max_ios_devices'] === 0)) {
            throw new InvalidArgumentException('All-in-One requires both Android and iOS allowances.');
        }
        if ((! $claims['desktop'] && ! $claims['mobile'] && $claims['offline_verification_seconds'] !== 0)
            || $claims['offline_verification_seconds'] > 7 * 24 * 60 * 60) {
            throw new InvalidArgumentException('Offline verification allowance is not valid for this policy.');
        }

        if (! is_array($claims['features']) || ! array_is_list($claims['features'])) {
            throw new InvalidArgumentException('Feature entitlements must be a list.');
        }

        foreach ($claims['features'] as $feature) {
            if (! is_string($feature) || preg_match('/\A[a-z][a-z0-9_.-]{0,63}\z/', $feature) !== 1) {
                throw new InvalidArgumentException('Invalid feature entitlement identifier.');
            }
        }
        if (count($claims['features']) !== count(array_unique($claims['features']))) {
            throw new InvalidArgumentException('Feature entitlements must be unique.');
        }

        if ($version === self::MODE_SCHEMA_VERSION) {
            foreach (['desktop', 'mobile'] as $channel) {
                $raw = $claims[$channel.'_mode'];
                $mode = is_string($raw) ? NativeOperatingMode::tryFrom($raw) : null;
                if ($mode === null || $claims[$channel] !== ($mode !== NativeOperatingMode::Disabled)) {
                    throw new InvalidArgumentException('Operating mode must match channel access.');
                }
                if ($mode->allowsLocalTransactions() && $claims['offline_verification_seconds'] === 0) {
                    throw new InvalidArgumentException('Local operations require a positive offline verification allowance.');
                }
            }
            if ($claims['desktop_cloud_sync'] !== ($claims['desktop_mode'] === NativeOperatingMode::Hybrid->value)) {
                throw new InvalidArgumentException('Desktop replication is allowed only in hybrid mode.');
            }
            if ($claims['max_lan_terminals'] > 0 && ! in_array($claims['desktop_mode'], [NativeOperatingMode::StandaloneOffline->value, NativeOperatingMode::Hybrid->value], true)) {
                throw new InvalidArgumentException('LAN terminals require an authorized local desktop host.');
            }
        }

        $normalized = [];
        foreach ($keys as $key) {
            $normalized[$key] = $claims[$key];
        }
        sort($normalized['features'], SORT_STRING);

        return new self($edition, $normalized);
    }

    public function allowsChannel(EntitlementChannel $channel): bool
    {
        return match ($channel) {
            EntitlementChannel::Web => $this->claims['web'],
            EntitlementChannel::Windows => $this->claims['desktop'] && $this->claims['max_windows_devices'] > 0,
            EntitlementChannel::Android => $this->claims['mobile'] && $this->claims['max_android_devices'] > 0,
            EntitlementChannel::Ios => $this->claims['mobile'] && $this->claims['max_ios_devices'] > 0,
            EntitlementChannel::DesktopCloudSync => $this->claims['desktop_cloud_sync'],
            EntitlementChannel::LanTerminal => $this->claims['desktop'] && $this->claims['max_lan_terminals'] > 0,
        };
    }

    public function usesExplicitModes(): bool
    {
        return $this->claims['schema_version'] === self::MODE_SCHEMA_VERSION;
    }

    public function assertPublishable(): void
    {
        if ($this->usesExplicitModes()) {
            throw new InvalidArgumentException('Explicit operating modes are staged only until client enforcement is released.');
        }
    }

    public function toArray(): array
    {
        return $this->claims;
    }
}
