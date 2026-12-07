<?php

return [
    'lease_observations_enabled' => false,
    'write_enabled' => false,
    'write_admin_ids' => [],
    'read_enabled' => (bool) env('DARMALTOON_LICENSE_SECURITY_READ_ENABLED', false),
    'read_admin_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('DARMALTOON_LICENSE_SECURITY_READ_ADMIN_IDS', ''))))),
];
