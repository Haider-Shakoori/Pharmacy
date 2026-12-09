<?php

return [
    'enabled' => (bool) env('LICENSE_TRIAL_REVIEW_ENABLED', false),
    'admin_ids' => array_values(array_filter(explode(',', (string) env('LICENSE_TRIAL_REVIEW_ADMIN_IDS', '')))),
];
