<?php

use App\Http\Controllers\Api\BranchScopeController;
use App\Http\Controllers\Api\ConnectedWindowsSyncController;
use App\Http\Controllers\Api\DarmaltoonLaunchOfferController;
use App\Http\Controllers\Api\DesktopAccessManagementController;
use App\Http\Controllers\Api\DesktopBatchImportApprovalController;
use App\Http\Controllers\Api\DesktopBranchReadController;
use App\Http\Controllers\Api\DesktopBranchTransferCommandController;
use App\Http\Controllers\Api\DesktopLicenseRefreshController;
use App\Http\Controllers\Api\DesktopSessionLoginController;
use App\Http\Controllers\Api\DesktopSessionRefreshController;
use App\Http\Controllers\Api\DesktopSyncPullController;
use App\Http\Controllers\Api\DesktopSyncPushController;
use App\Http\Controllers\Api\DesktopSyncStatusController;
use App\Http\Controllers\Api\DesktopUpdateManifestController;
use App\Http\Controllers\Api\LicenseActivationController;
use App\Http\Controllers\Api\MobileBranchOperationsController;
use App\Http\Controllers\Api\MobileDeviceRegistrationController;
use App\Http\Controllers\Api\MobileMedicineCreateController;
use App\Http\Controllers\Api\MobileMedicineDuplicateCheckController;
use App\Http\Controllers\Api\MobileSessionLoginController;
use App\Http\Controllers\Api\MobileSessionRefreshController;
use App\Http\Controllers\Api\MobileSyncPullController;
use App\Http\Controllers\Api\MobileSyncPushController;
use App\Http\Controllers\Api\NativeCsvController;
use App\Http\Controllers\Api\NativePurchasePreviewController;
use App\Http\Controllers\Api\OnlineMobileController;
use App\Http\Controllers\Api\ReleasedMobileActivationController;
use App\Http\Controllers\Api\StandaloneDeviceActivationController;
use App\Http\Controllers\Api\TrialDeviceRegistrationController;
use App\Http\Controllers\Api\WebsiteLeadImportController;
use App\Support\Licensing\DesktopRecoveryStaging;
use Illuminate\Support\Facades\Route;

DesktopRecoveryStaging::registerDenial();

Route::get('/v1/marketing/launch-offer', DarmaltoonLaunchOfferController::class)
    ->middleware('throttle:30,1');

Route::middleware('api.payload')->group(function (): void {
    Route::post('/v1/marketing/leads/import', WebsiteLeadImportController::class)
        ->middleware('throttle:15,1');
    Route::post('/v2/desktop/activation/challenge', [StandaloneDeviceActivationController::class, 'challenge'])
        ->middleware('throttle:license-activation');
    Route::post('/v2/desktop/activation/complete', [StandaloneDeviceActivationController::class, 'activate'])
        ->middleware('throttle:license-activation');

    Route::post('/v2/desktop/activation/refresh/challenge', [StandaloneDeviceActivationController::class, 'refreshChallenge'])
        ->middleware('throttle:license-activation');
    Route::post('/v2/desktop/activation/refresh/complete', [StandaloneDeviceActivationController::class, 'refresh'])
        ->middleware('throttle:license-activation');
    Route::post('/v2/desktop/activation/setup/confirm', [StandaloneDeviceActivationController::class, 'confirmSetup'])
        ->middleware('throttle:license-activation');

    Route::post('/v2/desktop/migration/challenge', [StandaloneDeviceActivationController::class, 'migrationChallenge'])
        ->middleware('throttle:license-activation');
    Route::post('/v2/desktop/migration/decision', [StandaloneDeviceActivationController::class, 'migrationDecision'])
        ->middleware('throttle:license-activation');

    Route::post('/v2/desktop/session/challenge', [StandaloneDeviceActivationController::class, 'sessionChallenge'])
        ->middleware('throttle:license-activation');
    Route::post('/v2/desktop/session/login', [StandaloneDeviceActivationController::class, 'signIn'])
        ->middleware('throttle:license-activation');

    Route::post('/v2/mobile/migration/review', [ReleasedMobileActivationController::class, 'migrationReview'])
        ->middleware('throttle:mobile-register');
    Route::post('/v2/mobile/migration/challenge', [ReleasedMobileActivationController::class, 'migrationChallenge'])
        ->middleware('throttle:mobile-register');
    Route::post('/v2/mobile/migration/decision', [ReleasedMobileActivationController::class, 'migrationDecision'])
        ->middleware('throttle:mobile-register');

    Route::post('/v2/mobile/activation/challenge', [ReleasedMobileActivationController::class, 'challenge'])
        ->middleware('throttle:mobile-register');
    Route::post('/v2/mobile/activation/complete', [ReleasedMobileActivationController::class, 'complete'])
        ->middleware('throttle:mobile-register');
    Route::post('/v2/mobile/activation/refresh/challenge', [ReleasedMobileActivationController::class, 'refreshChallenge'])
        ->middleware('throttle:license-activation');
    Route::post('/v2/mobile/activation/refresh/complete', [ReleasedMobileActivationController::class, 'refreshComplete'])
        ->middleware('throttle:license-activation');

    Route::post('/v1/license/activate', LicenseActivationController::class)
        ->middleware('throttle:license-activation');

    Route::post('/v1/desktop/license/refresh', DesktopLicenseRefreshController::class)
        ->middleware('throttle:license-activation');

    Route::post('/v1/desktop/session/login', DesktopSessionLoginController::class)
        ->middleware('throttle:license-activation');

    Route::post('/v1/desktop/session/refresh', DesktopSessionRefreshController::class)
        ->middleware('throttle:license-activation');

    Route::post('/v1/mobile/session/login', MobileSessionLoginController::class)
        ->middleware('throttle:mobile-register');
    Route::post('/v1/mobile/register', MobileDeviceRegistrationController::class)
        ->middleware('throttle:mobile-register');
    Route::post('/v1/mobile/trial/register', TrialDeviceRegistrationController::class)
        ->middleware('throttle:trial-register');
});

Route::prefix('/v2/mobile/online')
    ->middleware(['api.payload', 'throttle:mobile-api'])
    ->group(function (): void {
        Route::get('/access/branch-scope', [OnlineMobileController::class, 'scope']);
        Route::get('/pos/catalog', [OnlineMobileController::class, 'catalog']);
        Route::get('/pos/customers', [OnlineMobileController::class, 'customers']);
        Route::post('/pos/checkout', [OnlineMobileController::class, 'checkout']);
        Route::get('/pos/recover', [OnlineMobileController::class, 'recover']);
        Route::post('/pos/cancel', [OnlineMobileController::class, 'cancel']);
        Route::post('/commands/submit', [OnlineMobileController::class, 'command']);
        Route::post('/commands/receipt', [OnlineMobileController::class, 'commandReceipt']);
        Route::get('/dashboard', [OnlineMobileController::class, 'dashboard']);
        Route::get('/workspace/{kind}', [OnlineMobileController::class, 'workspace'])->whereIn('kind', ['stock', 'finance', 'transfers']);
        Route::get('/reports/detail', [OnlineMobileController::class, 'report']);
        Route::get('/reports/finance', [OnlineMobileController::class, 'historicalFinance']);
    });

Route::prefix('/v2/desktop')
    ->middleware(['api.payload', 'throttle:desktop-api'])
    ->group(function (): void {
        Route::get('/access/branch-scope', [ConnectedWindowsSyncController::class, 'scope']);
        Route::get('/dashboard', [ConnectedWindowsSyncController::class, 'dashboard']);
        Route::get('/pos/catalog', [ConnectedWindowsSyncController::class, 'posCatalog']);
        Route::get('/pos/customers', [ConnectedWindowsSyncController::class, 'posCustomers']);
        Route::get('/pos/receipt', [ConnectedWindowsSyncController::class, 'posReceipt']);
        Route::get('/stock/workspace', [ConnectedWindowsSyncController::class, 'stockWorkspace']);
        Route::get('/purchases/choices', [ConnectedWindowsSyncController::class, 'purchaseChoices']);
        Route::get('/settlements/choices', [ConnectedWindowsSyncController::class, 'settlementChoices']);
        Route::get('/sales/returns/sources', [ConnectedWindowsSyncController::class, 'saleReturnSources']);
        Route::post('/sales/returns/quote', [ConnectedWindowsSyncController::class, 'saleReturnQuote']);
        Route::get('/administration/workspace', [ConnectedWindowsSyncController::class, 'administration']);
        Route::get('/reports/details', [ConnectedWindowsSyncController::class, 'detailedReport']);
        Route::get('/finance/history', [ConnectedWindowsSyncController::class, 'historicalFinance']);
        Route::get('/finance/workspace', [ConnectedWindowsSyncController::class, 'financeWorkspace']);
        Route::get('/transfers/workspace', [ConnectedWindowsSyncController::class, 'transfers']);
        Route::get('/purchases/return/sources', [ConnectedWindowsSyncController::class, 'purchaseReturnSources']);
        Route::get('/purchases/corrections', [ConnectedWindowsSyncController::class, 'purchaseCorrections']);
        Route::get('/purchases/corrections/medicines', [ConnectedWindowsSyncController::class, 'correctionMedicines']);
        Route::post('/purchases/return/preview', [ConnectedWindowsSyncController::class, 'purchaseReturnPreview']);
        Route::get('/sync/status', [ConnectedWindowsSyncController::class, 'status']);
        Route::get('/sync/pull/{stream}', [ConnectedWindowsSyncController::class, 'pull']);
        Route::post('/sync/push/challenge', [ConnectedWindowsSyncController::class, 'pushChallenge'])->middleware('throttle:license-activation');
        Route::post('/sync/push', [ConnectedWindowsSyncController::class, 'push']);
    });

Route::prefix('/v1/desktop')
    ->middleware(['api.payload', 'throttle:desktop-api'])
    ->group(function (): void {
        Route::get('/update/manifest', DesktopUpdateManifestController::class);
        Route::get('/sync/status', DesktopSyncStatusController::class);
        Route::get('/access/branch-scope', [BranchScopeController::class, 'desktop']);
        Route::post('/branches/{branch}/batch-import-approvals', [DesktopBatchImportApprovalController::class, 'store'])->whereUlid('branch');
        Route::get('/branches/{branch}/batch-import-approvals/{approval}', [DesktopBatchImportApprovalController::class, 'show'])->whereUlid(['branch', 'approval']);
        Route::post('/branches/{branch}/batch-import-approvals/{approval}/revoke', [DesktopBatchImportApprovalController::class, 'revoke'])->whereUlid(['branch', 'approval']);
        Route::get('/branches/{branch}/locations/{location}/inventory-batches/{batch}/identity',
            [DesktopBranchReadController::class, 'batchIdentity'])->whereUlid(['branch', 'location', 'batch']);
        Route::get('/branches/{branch}/financial-report', [DesktopBranchReadController::class, 'finances'])->whereUlid('branch');
        Route::get('/branches/{branch}/transfers', [DesktopBranchReadController::class, 'transfers'])->whereUlid('branch');
        Route::get('/branches/{branch}/transfers/{transfer}', [DesktopBranchReadController::class, 'transfer'])->whereUlid(['branch', 'transfer']);
        Route::post('/branches/{branch}/transfers', [DesktopBranchTransferCommandController::class, 'store'])->whereUlid('branch');
        Route::post('/branches/{branch}/transfers/{transfer}/{action}', [DesktopBranchTransferCommandController::class, 'transition'])
            ->whereUlid(['branch', 'transfer'])->whereIn('action', ['approve', 'cancel', 'dispatch', 'receive']);
        Route::get('/csv/template', [NativeCsvController::class, 'desktopTemplate']);
        Route::post('/csv/import', [NativeCsvController::class, 'desktopImport']);
        Route::post('/purchases/return-preview', [NativePurchasePreviewController::class, 'desktop']);
        Route::post('/sync/push', DesktopSyncPushController::class);
        Route::get('/sync/pull/{stream}', DesktopSyncPullController::class);
        Route::get('/access', [DesktopAccessManagementController::class, 'index']);
        Route::post('/access/users', [DesktopAccessManagementController::class, 'storeUser']);
        Route::put('/access/users/{userId}', [DesktopAccessManagementController::class, 'updateUser']);
        Route::post('/access/roles', [DesktopAccessManagementController::class, 'storeRole']);
        Route::put('/access/roles/{roleId}', [DesktopAccessManagementController::class, 'updateRole']);
    });

Route::prefix('/v1/mobile')
    ->middleware(['api.payload', 'throttle:mobile-api'])
    ->group(function (): void {
        Route::post('/session/refresh', MobileSessionRefreshController::class);
        Route::get('/access/branch-scope', [BranchScopeController::class, 'mobile']);
        Route::get('/branches/{branch}/financial-report', [MobileBranchOperationsController::class, 'finances'])->whereUlid('branch');
        Route::post('/branches/{branch}/transfers', [MobileBranchOperationsController::class, 'store'])->whereUlid('branch');
        Route::post('/branches/{branch}/transfers/{transfer}/{action}', [MobileBranchOperationsController::class, 'transition'])
            ->whereUlid(['branch', 'transfer'])->whereIn('action', ['approve', 'cancel', 'dispatch', 'receive']);
        Route::post('/medicines/duplicate-check', MobileMedicineDuplicateCheckController::class);
        Route::post('/medicines', MobileMedicineCreateController::class);
        Route::get('/csv/template', [NativeCsvController::class, 'mobileTemplate']);
        Route::post('/csv/import', [NativeCsvController::class, 'mobileImport']);
        Route::post('/purchases/return-preview', [NativePurchasePreviewController::class, 'mobile']);
        Route::post('/sync/push', MobileSyncPushController::class);
        Route::get('/sync/pull/{stream}', MobileSyncPullController::class);
    });
