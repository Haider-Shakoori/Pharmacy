<?php

return [
    // Enable only after the installed Windows client and recovery path pass acceptance.
    'enabled' => false,

    // Separate release gate until connected desktop login and sync are wired and accepted.
    'connected_windows_enabled' => false,
    'explicit_online_mode_enabled' => false,

    // Dedicated operational routes require their own acceptance and rollout.
    'connected_windows_sync_enabled' => false,

    // Separate write gate: read-only acceptance never enables sale posting.
    'connected_windows_sale_write_enabled' => false,

    // Independently accepted device-proven online contracts; never offline grants.
    'connected_windows_purchase_write_enabled' => false,
    'connected_windows_adjustment_write_enabled' => false,
    'connected_windows_receive_purchase_enabled' => false,
    'connected_windows_settlement_enabled' => false,
    'connected_windows_write_off_enabled' => false,
    'connected_windows_sale_return_enabled' => false,
    'connected_windows_transfer_request_enabled' => false,
    'connected_windows_transfer_transition_enabled' => false,
    'connected_windows_cashier_shift_enabled' => false,
    'connected_windows_closing_transition_enabled' => false,
    'connected_windows_expense_enabled' => false,
    'connected_windows_expense_reversal_enabled' => false,
    'connected_windows_profile_settings_enabled' => false,

    // Separate opt-in for platform-issued, per-device connected grants.
    'connected_windows_grants_enabled' => false,
];
