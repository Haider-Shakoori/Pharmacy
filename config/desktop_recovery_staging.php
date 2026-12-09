<?php

return [
    'enabled' => env('DESKTOP_RECOVERY_STAGING_ENABLED', false),
    'denial_enabled' => env('DESKTOP_DENIAL_STAGING_ENABLED', false),
    'denial_lease_sha256' => env('DESKTOP_DENIAL_STAGING_LEASE_SHA256'),
    'admin_id' => env('DESKTOP_RECOVERY_STAGING_ADMIN_ID'),
    'tenant_id' => env('DESKTOP_RECOVERY_STAGING_TENANT_ID'),
    'activation_id' => env('DESKTOP_RECOVERY_STAGING_ACTIVATION_ID'),
    'review_digest' => env('DESKTOP_RECOVERY_STAGING_REVIEW_DIGEST'),
];
