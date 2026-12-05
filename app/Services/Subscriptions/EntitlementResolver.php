<?php

namespace App\Services\Subscriptions;

use InvalidArgumentException;
use JsonException;

final class EntitlementResolver
{
    /**
     * SQL NULL alone represents the legacy contract. A configured plan never
     * implicitly changes an existing customer's entitlements.
     */
    public function resolveSubscription(string|array|null $snapshot): ?EntitlementPolicy
    {
        if ($snapshot === null) {
            return null;
        }

        if (is_string($snapshot)) {
            try {
                $snapshot = json_decode($snapshot, true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidArgumentException('Invalid stored entitlement JSON.', previous: $exception);
            }
        }
        if (! is_array($snapshot)) {
            throw new InvalidArgumentException('Stored entitlements must be an object.');
        }

        return EntitlementPolicy::fromArray($snapshot);
    }

    /**
     * Validate a plan template and apply explicit per-customer overrides when
     * provisioning a snapshot. Persist the complete result, not the delta.
     * Existing customers must not be recalculated from a later plan edit.
     */
    public function provisionSnapshot(array $template, array $overrides = []): EntitlementPolicy
    {
        $base = EntitlementPolicy::fromArray($template)->toArray();

        foreach (['schema_version', 'entitlement_version'] as $reserved) {
            if (array_key_exists($reserved, $overrides)) {
                throw new InvalidArgumentException("{$reserved} must not be set through overrides.");
            }
        }

        return EntitlementPolicy::fromArray(array_replace($base, $overrides));
    }
}
