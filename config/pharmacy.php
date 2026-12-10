<?php

return [
    'native_walk_in_adjustment_v1' => false,
    'native_purchase_return_v1' => false,
    'native_purchase_correction_v1' => false,
    'native_desktop_purchase_commands' => false,
    'native_csv_import_v1' => false,

    'branch_management' => [
        'live_assignment_publication' => false,
        // Do not enable until the supported desktop independently enforces signed scope.
        'desktop_offline_grants' => false,
        'mobile_offline_grants' => false,
        'mobile_operations' => false,
        'mobile_extended_transactions' => false,
        'desktop_read_models' => false,
        'desktop_transfer_commands' => false,
        'desktop_adjustment_sync' => false,
        'desktop_batch_import_approvals' => false,
    ],

    'marketing_leads' => [
        'import_token' => env('DARMALTOON_LEAD_IMPORT_TOKEN', ''),
    ],
    // Enable only after production presentation assets and visual acceptance are complete.
    'reference_dashboard_enabled' => env('PHARMACY_REFERENCE_DASHBOARD_ENABLED', false),
    'gsc_credentials_path' => env('GSC_SERVICE_ACCOUNT_JSON', ''),
    'gsc_site_url' => env('GSC_SITE_URL', 'https://darmaltoon.com/'),
    'marketing_analytics_db_path' => env('DARMALTOON_MARKETING_ANALYTICS_DB', dirname(base_path()).'/.darmaltoon-analytics/metrics.sqlite'),
    'deployment_host' => env('PHARMACY_DEPLOYMENT_HOST', 'darmaltoon.com'),
    'tenant_domain' => env('PHARMACY_TENANT_DOMAIN', 'darmaltoon.com'),
    'platform_domain' => env('PHARMACY_PLATFORM_DOMAIN', 'darmaltoon.com'),
    'platform_path_prefix' => trim((string) env('PHARMACY_PLATFORM_PATH_PREFIX', 'platform'), '/'),
    'registration_domain' => env('PHARMACY_REGISTRATION_DOMAIN', 'darmaltoon.com'),
    'api_domain' => env('PHARMACY_API_DOMAIN', 'darmaltoon.com'),
    'downloads_domain' => env('PHARMACY_DOWNLOADS_DOMAIN', 'darmaltoon.com'),
    'reserved_subdomains' => [
        'www', 'platform', 'register', 'signup', 'api', 'downloads',
        'admin', 'account', 'billing', 'status', 'support', 'docs',
        'assets', 'cdn', 'static', 'app', 'system', 'demo', 'test',
        'mail', 'webmail', 'cpanel', 'whm', 'ftp', 'webdisk',
        'autodiscover', 'autoconfig', 'smtp', 'imap', 'pop', 'mx', 'ns1', 'ns2',
    ],
    'currency' => env('PHARMACY_CURRENCY', 'AFN'),
    'timezone' => env('APP_TIMEZONE', 'Asia/Kabul'),
    'locales' => ['en', 'fa', 'ps'],
    'rtl_locales' => ['fa', 'ps'],

    'performance' => [
        'default_page_size' => 25,
        'max_page_size' => 100,
        'sync_page_size' => 100,
        'sync_max_page_size' => 250,
        'server_side_search' => true,
        'delta_sync' => true,
        'external_fonts' => false,
    ],

    'security' => [
        'hsts_enabled' => (bool) env('SECURITY_HSTS_ENABLED', true),
        'hsts_max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000),
        'max_api_payload_bytes' => (int) env('SECURITY_MAX_API_PAYLOAD_BYTES', 262144),
        'max_signed_token_bytes' => (int) env('SECURITY_MAX_SIGNED_TOKEN_BYTES', 8192),
        'token_clock_skew_seconds' => (int) env('SECURITY_TOKEN_CLOCK_SKEW_SECONDS', 300),
    ],

    'trial' => [
        'days' => 7,
    ],

    'offline' => [
        'mobile_first' => true,
        'default_license_grace_days' => 7,
    ],

    'desktop_updates' => [
        'manifest_directory' => env(
            'DESKTOP_UPDATE_MANIFEST_DIR',
            storage_path('app/private/desktop-updates'),
        ),
    ],

    'mobile' => [
        'lan_origins' => json_decode((string) env('PHARMACY_MOBILE_LAN_ORIGINS_JSON', '{}'), true) ?: [],
        'lan_service_origin' => env('PHARMACY_MOBILE_LAN_SERVICE_ORIGIN'),
        'android_download_url' => env('PHARMACY_ANDROID_APK_URL', '/downloads/businessos-pharmacy.apk'),
    ],

    'license' => [
        'key_prefix' => 'PHM',
        'signing_private_key' => env('LICENSE_SIGNING_PRIVATE_KEY_B64'),
        'signing_public_key' => env('LICENSE_SIGNING_PUBLIC_KEY_B64'),
    ],

    'provisioning' => [
        'driver' => env('TENANCY_DB_PROVISIONER', 'local'),
        'readiness_timeout_seconds' => (int) env('TENANT_READINESS_TIMEOUT_SECONDS', 8),
    ],

    'cpanel' => [
        'host' => env('CPANEL_API_HOST'),
        'username' => env('CPANEL_USERNAME'),
        'api_token' => env('CPANEL_API_TOKEN'),
        'database_prefix' => env('CPANEL_DATABASE_PREFIX', env('CPANEL_USERNAME') ? env('CPANEL_USERNAME').'_' : ''),
        'database_user' => env('CPANEL_DATABASE_USER'),
        'timeout_seconds' => (int) env('CPANEL_API_TIMEOUT_SECONDS', 15),
        'verify_tls' => (bool) env('CPANEL_VERIFY_TLS', true),
        'tenant_document_root' => env('CPANEL_TENANT_DOCUMENT_ROOT', public_path()),
        'tenant_domain_mode' => 'subdomain',
    ],

    'platform' => [
        'bootstrap_admin' => [
            'name' => env('PLATFORM_ADMIN_NAME', 'Platform Administrator'),
            'email' => env('PLATFORM_ADMIN_EMAIL'),
            'password' => env('PLATFORM_ADMIN_PASSWORD'),
        ],
    ],
];
