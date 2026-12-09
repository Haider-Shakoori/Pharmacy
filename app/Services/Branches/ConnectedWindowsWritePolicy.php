<?php

namespace App\Services\Branches;

/** Released Windows writes have independent default-off gates, never legacy fallback. */
final class ConnectedWindowsWritePolicy
{
    public const FLAGS = [
        'sale.completed' => 'connected_windows_sale_write_enabled',
        'purchase.return.v1' => 'connected_windows_purchase_write_enabled',
        'purchase.correction.v1' => 'connected_windows_purchase_write_enabled',
        'purchase.correction.complete.v1' => 'connected_windows_purchase_write_enabled',
        'inventory.adjusted' => 'connected_windows_adjustment_write_enabled',
        'connected.purchase.receive.v1' => 'connected_windows_receive_purchase_enabled',
    ];

    public static function enabled(string $type): bool
    {
        $flag = self::FLAGS[$type] ?? null;

        return $flag !== null && config('license_standalone_activation.'.$flag) === true;
    }

    public static function anyEnabled(): bool
    {
        foreach (array_keys(self::FLAGS) as $type) {
            if (self::enabled($type)) {
                return true;
            }
        }

        return false;
    }

    public static function disabledCode(string $type): string
    {
        return match ($type) {
            'sale.completed' => 'windows_sale_write_disabled',
            'purchase.return.v1', 'purchase.correction.v1', 'purchase.correction.complete.v1' => 'windows_purchase_write_disabled',
            'inventory.adjusted' => 'windows_adjustment_write_disabled',
            'connected.purchase.receive.v1' => 'windows_receive_purchase_disabled',
            default => 'branch_event_not_supported',
        };
    }
}
