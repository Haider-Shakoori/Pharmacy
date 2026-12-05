<?php

namespace App\Support;

use App\Models\PlatformAdmin;

final class EntitlementAdminAccess
{
    public static function allows(mixed $actor, string $scope): bool
    {
        $key = match ($scope) {
            'plans' => 'plan_admin_ids',
            'customers' => 'customer_admin_ids',
            default => null,
        };

        return $key !== null
            && config('entitlement_admin.enabled') === true
            && $actor instanceof PlatformAdmin
            && $actor->is_active
            && in_array((string) $actor->getKey(), (array) config("entitlement_admin.{$key}", []), true);
    }
}
