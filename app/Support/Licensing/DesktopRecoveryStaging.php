<?php

namespace App\Support\Licensing;

use App\Http\Controllers\Platform\DesktopDenialStagingController;
use App\Http\Controllers\Platform\DesktopRecoveryStagingController;
use App\Http\Middleware\RequireRecoveryStagingCsrf;
use App\Models\PlatformAdmin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

final class DesktopRecoveryStaging
{
    public const HOST = 'desktop-licensing-staging.darmaltoon.test';

    public const PATH = '/__staging/desktop-recovery';

    public const ROUTE = 'staging.desktop-recovery';

    public const DENIAL_PATH = '/__staging/desktop-refresh-denial';

    public const DENIAL_ROUTE = 'staging.desktop-refresh-denial';

    public static function register(): void
    {
        if (! self::enabled()) {
            return;
        }

        Route::domain(self::HOST)
            ->post(self::PATH, DesktopRecoveryStagingController::class)
            ->middleware(RequireRecoveryStagingCsrf::class)
            ->name(self::ROUTE);
    }

    public static function registerDenial(): void
    {
        if (self::denialEnabled()) {
            Route::domain(self::HOST)
                ->post(self::DENIAL_PATH, DesktopDenialStagingController::class)
                ->middleware('api.payload')
                ->name(self::DENIAL_ROUTE);
        }
    }

    public static function denialEnabled(): bool
    {
        $fingerprint = config('desktop_recovery_staging.denial_lease_sha256');

        return self::enabled()
            && config('desktop_recovery_staging.denial_enabled') === true
            && is_string($fingerprint) && preg_match('/\A[a-f0-9]{64}\z/', $fingerprint) === 1;
    }

    public static function enabled(): bool
    {
        $settings = config('desktop_recovery_staging');
        if (! app()->environment('staging') || config('app.env') !== 'staging'
            || config('app.debug') !== false || ($settings['enabled'] ?? false) !== true
            || config('pharmacy.platform_domain') !== self::HOST) {
            return false;
        }

        foreach (['admin_id', 'tenant_id', 'activation_id'] as $field) {
            $id = $settings[$field] ?? null;
            if (! is_string($id) || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/', $id) !== 1) {
                return false;
            }
        }
        $digest = $settings['review_digest'] ?? null;

        return is_string($digest) && preg_match('/\A[a-f0-9]{64}\z/', $digest) === 1
            && self::isolatedConnection(config('database.connections.central', []));
    }

    public static function hasIsolatedResolvedConnection(): bool
    {
        return self::isolatedConnection(DB::connection('central')->getConfig());
    }

    public static function approves(PlatformAdmin $admin, array $scope, string $digest): bool
    {
        return self::enabled()
            && $admin->getKey() === config('desktop_recovery_staging.admin_id')
            && ($scope['tenant_id'] ?? null) === config('desktop_recovery_staging.tenant_id')
            && ($scope['activation_id'] ?? null) === config('desktop_recovery_staging.activation_id')
            && hash_equals(config('desktop_recovery_staging.review_digest'), $digest);
    }

    private static function isolatedConnection(array $config): bool
    {
        $file = storage_path('app/private/desktop-recovery-staging.sqlite');
        $database = $config['database'] ?? null;

        return ($config['driver'] ?? null) === 'sqlite'
            && empty($config['url']) && empty($config['read']) && empty($config['write'])
            && ($database === ':memory:' || ($database === $file && is_file($file) && realpath($file) === $file));
    }
}
