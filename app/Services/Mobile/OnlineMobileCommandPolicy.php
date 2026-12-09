<?php

namespace App\Services\Mobile;

/** Independent rollout gates. No legacy sync events or arbitrary handlers. */
final class OnlineMobileCommandPolicy
{
    public const TYPES = [
        'connected.purchase.receive.v1' => 'purchases',
        'mobile.branch.inventory.adjust' => 'inventory',
        'mobile.branch.sale.return' => 'returns',
        'connected.branch.transfer.request.v1' => 'transfers',
        'connected.branch.transfer.transition.v1' => 'transfers',
        'connected.expense.post.v1' => 'expenses',
        'connected.expense.reverse.v1' => 'expenses',
        'mobile.branch.closing.transition' => 'closing',
    ];

    public static function enabled(string $type): bool
    {
        return isset(self::TYPES[$type])
            && config('license_released_mobile.online_only_enabled') === true
            && config('license_released_mobile.online_commands_enabled') === true
            && config('license_released_mobile.online_command_groups.'.self::TYPES[$type]) === true;
    }
}
