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
        'mobile.customer.payment' => 'connected_windows_settlement_enabled',
        'mobile.supplier.payment' => 'connected_windows_settlement_enabled',
        'mobile.inventory.write_off' => 'connected_windows_write_off_enabled',
        'mobile.branch.sale.return' => 'connected_windows_sale_return_enabled',
        'connected.branch.transfer.request.v1' => 'connected_windows_transfer_request_enabled',
        'connected.branch.transfer.transition.v1' => 'connected_windows_transfer_transition_enabled',
        'mobile.cashier.shift' => 'connected_windows_cashier_shift_enabled',
        'mobile.branch.closing.transition' => 'connected_windows_closing_transition_enabled',
        'connected.expense.post.v1' => 'connected_windows_expense_enabled',
        'connected.expense.reverse.v1' => 'connected_windows_expense_reversal_enabled',
        'connected.settings.profile.v1' => 'connected_windows_profile_settings_enabled',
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
            'mobile.customer.payment', 'mobile.supplier.payment' => 'windows_settlement_disabled',
            'mobile.inventory.write_off' => 'windows_write_off_disabled',
            'mobile.branch.sale.return' => 'windows_sale_return_disabled',
            'connected.branch.transfer.request.v1' => 'windows_transfer_request_disabled',
            'connected.branch.transfer.transition.v1' => 'windows_transfer_transition_disabled',
            'mobile.cashier.shift' => 'windows_cashier_shift_disabled',
            'mobile.branch.closing.transition' => 'windows_closing_transition_disabled',
            'connected.expense.post.v1' => 'windows_expense_disabled',
            'connected.expense.reverse.v1' => 'windows_expense_reversal_disabled',
            'connected.settings.profile.v1' => 'windows_profile_settings_disabled',
            default => 'branch_event_not_supported',
        };
    }
}
