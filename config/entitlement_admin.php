<?php

return [
    'enabled' => (bool) env('DARMALTOON_ENTITLEMENT_ADMIN_ENABLED', false),
    'plan_admin_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('DARMALTOON_ENTITLEMENT_PLAN_ADMIN_IDS', ''))))),
    'customer_admin_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('DARMALTOON_ENTITLEMENT_CUSTOMER_ADMIN_IDS', ''))))),
];
