<?php

use App\Http\Controllers\Health\ReadinessController;
use App\Http\Controllers\Platform\Account\PasswordController as PlatformPasswordController;
use App\Http\Controllers\Platform\Auth\LoginController as PlatformLoginController;
use App\Http\Controllers\Platform\ConnectedWindowsActivationGrantController;
use App\Http\Controllers\Platform\DarmaltoonCommercialPaymentController;
use App\Http\Controllers\Platform\DashboardController as PlatformDashboardController;
use App\Http\Controllers\Platform\EntitlementConfigurationController;
use App\Http\Controllers\Platform\HostedEntitlementSuccessorController;
use App\Http\Controllers\Platform\LicenseController;
use App\Http\Controllers\Platform\LicenseSecurityCenterController;
use App\Http\Controllers\Platform\PlanController;
use App\Http\Controllers\Platform\ReleasedDeviceSupportController;
use App\Http\Controllers\Platform\ReleasedSubscriptionSupportController;
use App\Http\Controllers\Platform\StandaloneAllocationController;
use App\Http\Controllers\Platform\SubscriptionController;
use App\Http\Controllers\Platform\SubscriptionMonitoringController;
use App\Http\Controllers\Platform\TenantAccessEmailController;
use App\Http\Controllers\Platform\TenantAccessWhatsAppController;
use App\Http\Controllers\Platform\TenantController;
use App\Http\Controllers\Platform\TenantProvisioningRetryController;
use App\Http\Controllers\Platform\TenantStatusController;
use App\Http\Controllers\Platform\TenantTrialController;
use App\Http\Controllers\Platform\TrialHistoryReviewController;
use App\Http\Controllers\Platform\TrialRequestController;
use App\Http\Controllers\Platform\WebsiteAnalyticsController;
use App\Http\Controllers\Platform\WebsiteLeadController;
use App\Http\Controllers\PublicTrialRequestController;
use App\Http\Middleware\ExcludeOwnerMarketingVisits;
use App\Support\Licensing\DesktopRecoveryStaging;
use Illuminate\Support\Facades\Route;

DesktopRecoveryStaging::register();

$platformRoutes = static function (): void {
    Route::middleware('guest:platform')->group(function (): void {
        Route::get('/login', [PlatformLoginController::class, 'create'])->name('login');
        Route::post('/login', [PlatformLoginController::class, 'store'])
            ->middleware('throttle:platform-login')
            ->name('login.store');
    });

    Route::middleware(['auth:platform', ExcludeOwnerMarketingVisits::class])->group(function (): void {
        Route::get('/', PlatformDashboardController::class)->name('dashboard');
        Route::post('/logout', [PlatformLoginController::class, 'destroy'])->name('logout');

        Route::get('/account/password', [PlatformPasswordController::class, 'edit'])
            ->name('account.password.edit');
        Route::put('/account/password', [PlatformPasswordController::class, 'update'])
            ->name('account.password.update');

        Route::get('/tenants/{tenant}/logins', [TenantController::class, 'logins'])
            ->name('tenants.logins');
        Route::resource('tenants', TenantController::class)->except(['show', 'destroy']);
        Route::put('/tenants/{tenant}/status/{status}', TenantStatusController::class)
            ->whereIn('status', ['active', 'suspended', 'archived'])
            ->name('tenants.status');

        Route::post('/tenants/{tenant}/send-access-email', TenantAccessEmailController::class)
            ->middleware('throttle:5,1')->name('tenants.send-access-email');
        Route::post('/tenants/{tenant}/send-access-whatsapp', TenantAccessWhatsAppController::class)
            ->middleware('throttle:3,1')->name('tenants.send-access-whatsapp');

        Route::post('/tenants/{tenant}/retry-provisioning', TenantProvisioningRetryController::class)
            ->name('tenants.retry-provisioning');

        Route::post('/tenants/{tenant}/trial/start', TenantTrialController::class)
            ->name('tenants.trial.start');

        Route::get('/trial-requests', [TrialRequestController::class, 'index'])
            ->name('trial-requests.index');
        Route::post('/trial-requests/{trialRequest}/approve', [TrialRequestController::class, 'approve'])
            ->name('trial-requests.approve');
        Route::post('/trial-requests/{trialRequest}/reject', [TrialRequestController::class, 'reject'])
            ->name('trial-requests.reject');

        Route::get('/demo-requests', [WebsiteLeadController::class, 'index'])->name('demo-requests.index');
        Route::get('/demo-requests/{websiteLead}', [WebsiteLeadController::class, 'show'])->name('demo-requests.show');
        Route::put('/demo-requests/{websiteLead}', [WebsiteLeadController::class, 'update'])->name('demo-requests.update');

        Route::resource('plans', PlanController::class)->except(['show', 'destroy']);

        Route::get('/subscriptions', [SubscriptionController::class, 'index'])->name('subscriptions.index');
        Route::get('/monitoring', SubscriptionMonitoringController::class)->name('monitoring.index');
        Route::get('/license-security', LicenseSecurityCenterController::class)->name('license-security.index');
        Route::get('/license-security/trial-reviews', [TrialHistoryReviewController::class, 'index'])->name('license-security.trial-reviews.index');
        Route::post('/license-security/trial-reviews/{review}/decision', [TrialHistoryReviewController::class, 'decide'])->middleware('throttle:10,1')->name('license-security.trial-reviews.decide');
        Route::get('/analytics', [WebsiteAnalyticsController::class, 'index'])->name('analytics.index');
        Route::post('/analytics/search-queries', [WebsiteAnalyticsController::class, 'importQueries'])
            ->middleware('throttle:5,1')->name('analytics.queries.import');
        Route::post('/analytics/ai-mentions', [WebsiteAnalyticsController::class, 'storeMention'])
            ->middleware('throttle:10,1')->name('analytics.mentions.store');
        Route::post('/subscriptions/{tenant}/commercial/first-payment', [DarmaltoonCommercialPaymentController::class, 'initial'])
            ->name('subscriptions.commercial.initial')->middleware('throttle:5,1');
        Route::post('/subscriptions/{tenant}/commercial/renew', [DarmaltoonCommercialPaymentController::class, 'renew'])
            ->name('subscriptions.commercial.renew')->middleware('throttle:5,1');
        Route::get('/plans/{plan}/entitlements/edit', [EntitlementConfigurationController::class, 'editPlan'])
            ->name('entitlements.plans.edit');
        Route::put('/plans/{plan}/entitlements', [EntitlementConfigurationController::class, 'updatePlan'])
            ->name('entitlements.plans.update');
        Route::get('/subscriptions/{tenant}/entitlements/edit', [EntitlementConfigurationController::class, 'editCustomer'])
            ->name('entitlements.customers.edit');
        Route::put('/subscriptions/{tenant}/entitlements', [EntitlementConfigurationController::class, 'updateCustomer'])
            ->name('entitlements.customers.update');

        Route::get('/subscriptions/{tenant}/edit', [SubscriptionController::class, 'edit'])->name('subscriptions.edit');
        Route::put('/subscriptions/{tenant}', [SubscriptionController::class, 'update'])->name('subscriptions.update');

        Route::get('/subscriptions/{tenant}/entitlements/review-successor', [HostedEntitlementSuccessorController::class, 'review'])
            ->middleware('throttle:15,1')->name('entitlements.customers.review-successor');
        Route::post('/subscriptions/{tenant}/entitlements/publish-successor', HostedEntitlementSuccessorController::class)
            ->middleware('throttle:10,1')->name('entitlements.customers.publish-successor');
        Route::get('/licenses', [LicenseController::class, 'index'])->name('licenses.index');
        Route::get('/licenses/{subscription}', [LicenseController::class, 'show'])->name('licenses.show');
        Route::post('/license-security/subscriptions/{subscription}/lifecycle', ReleasedSubscriptionSupportController::class)
            ->middleware('throttle:10,1')->name('license-security.lifecycle');
        Route::post('/license-security/subscriptions/{subscription}/activations/{activation}/revoke', [ReleasedDeviceSupportController::class, 'revoke'])
            ->middleware('throttle:10,1')->name('license-security.device-revoke');
        Route::post('/license-security/subscriptions/{subscription}/connected-windows-grant', ConnectedWindowsActivationGrantController::class)
            ->middleware('throttle:10,1')->name('license-security.connected-windows-grant');
        Route::get('/license-security/subscriptions/{subscription}/standalone-allocations', [StandaloneAllocationController::class, 'show'])
            ->name('license-security.standalone-allocations');
        Route::post('/license-security/subscriptions/{subscription}/standalone-allocation/replace', [StandaloneAllocationController::class, 'replace'])
            ->middleware('throttle:10,1')->name('license-security.standalone-replace');
        Route::post('/license-security/subscriptions/{subscription}/standalone-allocation', StandaloneAllocationController::class)
            ->middleware('throttle:10,1')->name('license-security.standalone-allocation');
        Route::post('/licenses/{subscription}/regenerate', [LicenseController::class, 'regenerate'])->name('licenses.regenerate');
        Route::post('/licenses/{subscription}/revoke', [LicenseController::class, 'revoke'])->name('licenses.revoke');
        Route::post('/licenses/{subscription}/windows/reassign', [LicenseController::class, 'reassignWindows'])
            ->name('licenses.windows.reassign');
        Route::post('/licenses/{subscription}/activations/{activation}/force-sign-out', [LicenseController::class, 'forceSignOut'])
            ->name('licenses.activations.force-sign-out');
        Route::post('/licenses/{subscription}/activations/{activation}/revoke', [LicenseController::class, 'revokeActivation'])
            ->name('licenses.activations.revoke');
    });
};

// Canonical central health surface.
Route::domain(config('pharmacy.api_domain'))->group(function (): void {
    Route::get('/ready', ReadinessController::class)->name('api.ready');
});

// Canonical public trial/registration surface.
Route::domain(config('pharmacy.registration_domain'))->group(function (): void {
    Route::get('/ready', ReadinessController::class)->name('health.ready');
    Route::get('/', [PublicTrialRequestController::class, 'create'])->name('trial.request');
    Route::post('/trial-request', [PublicTrialRequestController::class, 'store'])
        ->middleware('throttle:5,10')
        ->name('trial.request.store');
});

$platformDomain = (string) config('pharmacy.platform_domain');
$deploymentHost = (string) config('pharmacy.deployment_host');
$platformPathPrefix = (string) config('pharmacy.platform_path_prefix', '');

if ($platformDomain === $deploymentHost) {
    // Single-host deployment: keep the canonical platform route names under /platform.
    Route::domain($deploymentHost)
        ->prefix('platform')
        ->name('platform.')
        ->group($platformRoutes);
} else {
    // Dedicated platform host: canonical routes have no /platform prefix.
    Route::domain($platformDomain)
        ->prefix($platformPathPrefix)
        ->name('platform.')
        ->group($platformRoutes);
}

// Public central-host routes and, when needed, compatibility platform routes.
Route::domain($deploymentHost)->group(function () use (
    $platformRoutes,
    $platformDomain,
    $deploymentHost,
): void {
    Route::get('/ready', ReadinessController::class)->name('legacy.health.ready');
    Route::get('/', [PublicTrialRequestController::class, 'create'])->name('legacy.trial.request');
    Route::post('/trial-request', [PublicTrialRequestController::class, 'store'])
        ->middleware('throttle:5,10')
        ->name('legacy.trial.request.store');

    if ($platformDomain !== $deploymentHost) {
        Route::prefix('platform')
            ->name('legacy.platform.')
            ->group($platformRoutes);
    }
});
