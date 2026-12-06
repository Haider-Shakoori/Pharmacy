<?php

return [
    // Enable only after the installed Windows client and recovery path pass acceptance.
    'enabled' => false,

    // Separate release gate until connected desktop login and sync are wired and accepted.
    'connected_windows_enabled' => false,

    // Separate opt-in for platform-issued, per-device connected grants.
    'connected_windows_grants_enabled' => false,
];
