<?php

return [
    // A deployment gate, not permission to publish or activate a quota.
    // Each tenant still requires its own explicitly published policy.
    'enabled' => (bool) env('TENANT_QUOTAS_ENABLED', false),
];
