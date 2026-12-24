<?php

declare(strict_types=1);

use App\Http\Controllers\Api\BranchScopeController;
use App\Http\Controllers\Pharmacy\AccountingAdjustmentController;
use App\Http\Controllers\Pharmacy\AccountingController;
use App\Http\Controllers\Pharmacy\AccountStatementController;
use App\Http\Controllers\Pharmacy\AlertController;
use App\Http\Controllers\Pharmacy\AlertHistoryController;
use App\Http\Controllers\Pharmacy\Auth\FirstPasswordController;
use App\Http\Controllers\Pharmacy\Auth\LoginController as PharmacyLoginController;
use App\Http\Controllers\Pharmacy\BatchStatusController;
use App\Http\Controllers\Pharmacy\BranchReportController;
use App\Http\Controllers\Pharmacy\BranchTransferController;
use App\Http\Controllers\Pharmacy\BranchWorkspaceController;
use App\Http\Controllers\Pharmacy\CustomerController;
use App\Http\Controllers\Pharmacy\DailyClosingController;
use App\Http\Controllers\Pharmacy\DashboardController as PharmacyDashboardController;
use App\Http\Controllers\Pharmacy\EditionTransitionConsentController;
use App\Http\Controllers\Pharmacy\ExpenseController;
use App\Http\Controllers\Pharmacy\GoodsReceiptController;
use App\Http\Controllers\Pharmacy\GoodsReceiptInventoryController;
use App\Http\Controllers\Pharmacy\HeldPosInvoiceController;
use App\Http\Controllers\Pharmacy\InventoryAdjustmentController;
use App\Http\Controllers\Pharmacy\InventoryController;
use App\Http\Controllers\Pharmacy\InventoryLocationController;
use App\Http\Controllers\Pharmacy\LabelPrintingController;
use App\Http\Controllers\Pharmacy\MedicineController as PharmacyMedicineController;
use App\Http\Controllers\Pharmacy\MedicineReferenceController as PharmacyMedicineReferenceController;
use App\Http\Controllers\Pharmacy\OpeningStockController;
use App\Http\Controllers\Pharmacy\PosController;
use App\Http\Controllers\Pharmacy\PurchaseInvoiceController;
use App\Http\Controllers\Pharmacy\PurchaseOrderController;
use App\Http\Controllers\Pharmacy\ReportController;
use App\Http\Controllers\Pharmacy\RoleController as PharmacyRoleController;
use App\Http\Controllers\Pharmacy\SafeController;
use App\Http\Controllers\Pharmacy\SaleReturnController;
use App\Http\Controllers\Pharmacy\SettingsController as PharmacySettingsController;
use App\Http\Controllers\Pharmacy\SupplierController;
use App\Http\Controllers\Pharmacy\SupplierPaymentController;
use App\Http\Controllers\Pharmacy\SupplierReturnController;
use App\Http\Controllers\Pharmacy\UserController as PharmacyUserController;
use App\Http\Controllers\Platform\PharmacyAccessSetupController;
use App\Http\Middleware\EnforceFirstPasswordChange;
use App\Http\Middleware\EnforceWebBranchScope;
use App\Http\Middleware\RequirePharmacyWebChannel;
use App\Http\Middleware\SetTenantRouteDefaults;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

Route::domain('{pharmacy}.'.config('pharmacy.tenant_domain'))->middleware([
    'web',
    InitializeTenancyByDomain::class,
    PreventAccessFromCentralDomains::class,
    SetTenantRouteDefaults::class,
])->name('pharmacy.')->group(function (): void {
    Route::get('/set-password', [PharmacyAccessSetupController::class, 'show'])
        ->middleware(['signed', 'throttle:10,1'])->name('access.setup');
    Route::post('/set-password', [PharmacyAccessSetupController::class, 'update'])
        ->middleware(['signed', 'throttle:5,1'])->name('access.update');
    Route::get('/login', [PharmacyLoginController::class, 'create'])->middleware(RequirePharmacyWebChannel::class)->name('login');
    Route::post('/login', [PharmacyLoginController::class, 'store'])
        ->middleware(['throttle:pharmacy-login', RequirePharmacyWebChannel::class])
        ->name('login.store');

    Route::get('/locale/{locale}', function (string $locale) {
        abort_unless(in_array($locale, config('pharmacy.locales'), true), 404);
        session(['locale' => $locale]);

        return back();
    })->name('locale.switch');

    Route::middleware(['tenant.preferences', 'auth:web'])->group(function (): void {
        Route::post('/logout', [PharmacyLoginController::class, 'destroy'])->name('logout');

        Route::get('/password/change', [FirstPasswordController::class, 'edit'])->name('password.change');
        Route::put('/password/change', [FirstPasswordController::class, 'update'])->middleware('throttle:5,1')->name('password.change.update');

        Route::middleware([EnforceFirstPasswordChange::class, RequirePharmacyWebChannel::class, 'subscription.operational', EnforceWebBranchScope::class])->group(function (): void {
            Route::get('/branches/transfers', [BranchTransferController::class, 'index'])->name('transfers.index');
            Route::post('/branches/transfers', [BranchTransferController::class, 'store'])->name('transfers.store');
            Route::post('/branches/transfers/{transfer}/{action}', [BranchTransferController::class, 'transition'])->whereIn('action', ['approve', 'cancel', 'dispatch', 'receive'])->name('transfers.transition');
            Route::get('/branches/reports', [BranchReportController::class, 'index'])->middleware('permission:reports.view')->name('branches.reports.index');
            Route::get('/branches/reports/export', [BranchReportController::class, 'export'])->middleware('permission:reports.view')->name('branches.reports.export');
            Route::get('/branches/workspace', [BranchWorkspaceController::class, 'index'])->name('branches.workspace');
            Route::post('/branches/select', [BranchWorkspaceController::class, 'select'])->name('branches.select');
            Route::post('/users/{user}/branch-draft', [BranchWorkspaceController::class, 'draft'])->middleware('permission:users.manage')->name('branches.draft');
            Route::post('/users/{user}/branch-publish', [BranchWorkspaceController::class, 'publish'])->middleware('permission:users.manage')->name('branches.publish');
            Route::get('/access/branch-scope', [BranchScopeController::class, 'web'])->name('access.branch-scope');
            Route::get('/subscription/edition-transition', [EditionTransitionConsentController::class, 'review'])
                ->middleware('throttle:15,1')->name('subscription.edition-transition.review');
            Route::post('/subscription/edition-transition', [EditionTransitionConsentController::class, 'decide'])
                ->middleware('throttle:5,1')->name('subscription.edition-transition.decide');

            Route::get('/', PharmacyDashboardController::class)
                ->middleware('permission:dashboard.view')
                ->name('dashboard');
            Route::get('/alerts', AlertController::class)
                ->middleware('permission:dashboard.view')
                ->name('alerts.index');
            Route::post('/alerts/history/read', [AlertHistoryController::class, 'markAllRead'])
                ->middleware('permission:dashboard.view')
                ->name('alerts.history.read');
            Route::post('/alerts/history/clear', [AlertHistoryController::class, 'clear'])
                ->middleware('permission:dashboard.view')
                ->name('alerts.history.clear');

            Route::resource('users', PharmacyUserController::class)
                ->except(['show', 'destroy'])
                ->middleware('permission:users.manage');

            Route::resource('roles', PharmacyRoleController::class)
                ->except(['show', 'destroy'])
                ->middleware('permission:roles.manage');

            Route::post('/suppliers/{supplier}/returns', [SupplierReturnController::class, 'store'])->middleware(['permission:purchases.manage', 'permission:inventory.adjust'])->name('suppliers.returns.store');

            Route::get('/medicines/import-template', [PharmacyMedicineController::class, 'template'])->middleware('permission:medicines.manage')->name('medicines.import-template');
            Route::get('/labels', [LabelPrintingController::class, 'index'])->middleware('permission:medicines.manage')->name('labels.index');
            Route::get('/labels/designer', [LabelPrintingController::class, 'designer'])->middleware('permission:medicines.manage')->name('labels.designer');
            Route::match(['get', 'post'], '/labels/print', [LabelPrintingController::class, 'print'])->middleware('permission:medicines.manage')->name('labels.print');
            Route::post('/labels/designs', [LabelPrintingController::class, 'save'])->middleware('permission:medicines.manage')->name('labels.save');
            Route::post('/medicines/import', [PharmacyMedicineController::class, 'import'])->middleware('permission:medicines.manage')->name('medicines.import');
            Route::resource('medicines', PharmacyMedicineController::class)
                ->except(['show', 'destroy'])
                ->middleware('permission:medicines.manage');

            Route::get('/medicine-setup', [PharmacyMedicineReferenceController::class, 'index'])
                ->middleware('permission:medicines.manage')
                ->name('medicine-references.index');
            Route::post('/medicine-setup/{type}', [PharmacyMedicineReferenceController::class, 'store'])
                ->middleware('permission:medicines.manage')
                ->name('medicine-references.store');

            Route::get('/customers/{customer}/statement', [AccountStatementController::class, 'customer'])->middleware('permission:customers.manage')->name('customers.statement');
            Route::get('/suppliers/{supplier}/statement', [AccountStatementController::class, 'supplier'])->middleware('permission:purchases.manage')->name('suppliers.statement');

            Route::get('/customers/{customer}/payments/{payment}/receipt', [AccountStatementController::class, 'customerReceipt'])->middleware('permission:customers.manage')->name('customers.payments.receipt');
            Route::get('/suppliers/{supplier}/payments/{payment}/receipt', [AccountStatementController::class, 'supplierReceipt'])->middleware('permission:purchases.manage')->name('suppliers.payments.receipt');
            Route::get('/customers/{customer}/combined-receipt', [AccountStatementController::class, 'customerCombined'])->middleware('permission:customers.manage')->name('customers.combined-receipt');
            Route::get('/suppliers/{supplier}/combined-receipt', [AccountStatementController::class, 'supplierCombined'])->middleware('permission:purchases.manage')->name('suppliers.combined-receipt');
            Route::post('/customers/{customer}/bulk-payment', [AccountStatementController::class, 'customerBulk'])->middleware('permission:customers.manage')->name('customers.bulk-payment');
            Route::post('/suppliers/{supplier}/bulk-payment', [AccountStatementController::class, 'supplierBulk'])->middleware('permission:purchases.pay')->name('suppliers.bulk-payment');
            Route::post('/customers/{customer}/payments/{payment}/reverse', [AccountStatementController::class, 'reverseCustomer'])->middleware('permission:accounting.manage')->name('customers.payments.reverse');
            Route::post('/suppliers/{supplier}/payments/{payment}/reverse', [AccountStatementController::class, 'reverseSupplier'])->middleware('permission:accounting.manage')->name('suppliers.payments.reverse');
            Route::resource('suppliers', SupplierController::class)
                ->except(['show', 'destroy'])
                ->middleware('permission:purchases.manage');

            Route::post('/customers/{customer}/payments', [CustomerController::class, 'receivePayment'])->middleware('permission:customers.manage')->name('customers.payments.store');
            Route::resource('customers', CustomerController::class)
                ->except(['destroy'])
                ->middleware('permission:customers.manage');

            Route::middleware('permission:purchases.manage')->group(function (): void {
                Route::get('/purchase-orders', [PurchaseOrderController::class, 'index'])->name('purchase-orders.index');
                Route::get('/purchase-orders/create', [PurchaseOrderController::class, 'create'])->name('purchase-orders.create');
                Route::post('/purchase-orders', [PurchaseOrderController::class, 'store'])->name('purchase-orders.store');
                Route::get('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'show'])->name('purchase-orders.show');
                Route::get('/purchase-orders/{purchaseOrder}/edit', [PurchaseOrderController::class, 'edit'])->name('purchase-orders.edit');
                Route::put('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'update'])->name('purchase-orders.update');
                Route::post('/purchase-orders/{purchaseOrder}/reverse-unpaid', [PurchaseOrderController::class, 'reverseUnpaid'])->name('purchase-orders.reverse-unpaid');
                Route::post('/purchase-orders/{purchaseOrder}/return-line', [PurchaseOrderController::class, 'returnLine'])->name('purchase-orders.return-line');
                Route::post('/purchase-orders/{purchaseOrder}/apply-supplier-credit', [PurchaseOrderController::class, 'applySupplierCredit'])->name('purchase-orders.apply-supplier-credit');
                Route::post('/purchase-orders/{purchaseOrder}/submit', [PurchaseOrderController::class, 'submit'])->name('purchase-orders.submit');
                Route::post('/purchase-orders/{purchaseOrder}/cancel', [PurchaseOrderController::class, 'cancel'])->name('purchase-orders.cancel');

                Route::get('/purchase-orders/{purchaseOrder}/receipts/create', [GoodsReceiptController::class, 'create'])->name('purchase-receipts.create');
                Route::post('/purchase-orders/{purchaseOrder}/receipts', [GoodsReceiptController::class, 'store'])->name('purchase-receipts.store');
                Route::post('/purchase-orders/{purchaseOrder}/invoice', [PurchaseInvoiceController::class, 'store'])->name('purchase-invoices.store');
            });

            Route::post('/purchase-orders/{purchaseOrder}/approve', [PurchaseOrderController::class, 'approve'])
                ->middleware('permission:purchases.approve')
                ->name('purchase-orders.approve');

            Route::post('/purchase-invoices/{purchaseInvoice}/payments', [SupplierPaymentController::class, 'store'])
                ->middleware('permission:purchases.pay')
                ->name('supplier-payments.store');

            Route::middleware('permission:inventory.manage')->group(function (): void {
                Route::get('/inventory', [InventoryController::class, 'index'])->name('inventory.index');
                Route::get('/inventory/export', [InventoryController::class, 'export'])->name('inventory.export');
                Route::get('/inventory/import-template', [InventoryController::class, 'template'])->name('inventory.import-template');
                Route::post('/inventory/import', [InventoryController::class, 'import'])->name('inventory.import');
                Route::middleware(['permission:inventory.adjust', 'permission:accounting.manage'])->group(function (): void {
                    Route::get('/inventory/opening-stock/template', [OpeningStockController::class, 'template'])->name('inventory.opening-stock.template');
                    Route::post('/inventory/opening-stock', [OpeningStockController::class, 'store'])->name('inventory.opening-stock.store');
                    Route::post('/inventory/opening-stock/import', [OpeningStockController::class, 'import'])->name('inventory.opening-stock.import');
                });
                Route::get('/inventory/locations', [InventoryLocationController::class, 'index'])->name('inventory.locations');
                Route::post('/inventory/branches', [InventoryLocationController::class, 'storeBranch'])->name('inventory.branches.store');
                Route::patch('/inventory/branches/{branch}/status', [InventoryLocationController::class, 'branchStatus'])->name('inventory.branches.status');
                Route::post('/inventory/locations', [InventoryLocationController::class, 'storeLocation'])->name('inventory.locations.store');
                Route::get('/inventory/batches/{productBatch}', [InventoryController::class, 'show'])->name('inventory.show');
                Route::post('/goods-receipts/{goodsReceipt}/post-inventory', GoodsReceiptInventoryController::class)->name('inventory.receipts.post');
            });

            Route::post('/inventory/adjustments', [InventoryAdjustmentController::class, 'store'])
                ->middleware('permission:inventory.adjust')
                ->name('inventory.adjustments.store');

            Route::post('/inventory/batches/{productBatch}/status', BatchStatusController::class)
                ->middleware('permission:inventory.status')
                ->name('inventory.status');

            Route::middleware('permission:pos.sell')->group(function (): void {
                Route::get('/pos', [PosController::class, 'index'])->name('pos.index');
                Route::get('/pos/search', [PosController::class, 'search'])->name('pos.search');
                Route::get('/pos/held', [HeldPosInvoiceController::class, 'index'])->name('pos.held.index');
                Route::post('/pos/held', [HeldPosInvoiceController::class, 'store'])->name('pos.held.store');
                Route::get('/pos/held/{invoice}', [HeldPosInvoiceController::class, 'resume'])->whereUuid('invoice')->name('pos.held.resume');
                Route::post('/pos/held/{invoice}/checkout', [HeldPosInvoiceController::class, 'checkout'])->whereUuid('invoice')->name('pos.held.checkout');
                Route::get('/pos/invoices', [PosController::class, 'invoices'])->name('pos.invoices');
                Route::post('/pos/sales', [PosController::class, 'store'])->name('pos.store');
                Route::get('/pos/sales/{sale}/receipt', [PosController::class, 'receipt'])->name('pos.receipt');
            });

            Route::middleware('permission:returns.manage')->group(function (): void {
                Route::get('/pos/returns', [SaleReturnController::class, 'index'])->name('returns.index');
                Route::get('/pos/sales/{sale}/returns/create', [SaleReturnController::class, 'create'])->name('returns.create');
                Route::post('/pos/sales/{sale}/returns', [SaleReturnController::class, 'store'])->name('returns.store');
            });

            Route::get('/safe', [SafeController::class, 'index'])
                ->middleware('permission:safe.view')
                ->name('safe.index');
            Route::post('/safe/safes', [SafeController::class, 'storeSafe'])
                ->middleware('permission:safe.manage')
                ->name('safe.safes.store');
            Route::post('/safe/{cashSafe}/movements', [SafeController::class, 'movement'])
                ->middleware('permission:safe.manage')
                ->name('safe.movements.store');
            Route::post('/safe/{cashSafe}/pos-transfers/{cashierShift}', [SafeController::class, 'receiveShift'])
                ->middleware('permission:safe.transfer_pos')
                ->name('safe.pos-transfers.store');
            Route::post('/safe/{cashSafe}/closing/finalize', [SafeController::class, 'finalize'])
                ->middleware('permission:safe.close')
                ->name('safe.closing.finalize');
            Route::post('/safe/closings/{safeClosing}/approve', [SafeController::class, 'approve'])
                ->middleware('permission:safe.approve')
                ->name('safe.closing.approve');
            Route::post('/safe/closings/{safeClosing}/reopen', [SafeController::class, 'reopen'])
                ->middleware('permission:safe.reopen')
                ->name('safe.closing.reopen');

            Route::middleware('permission:daily_closing.perform')->group(function (): void {
                Route::get('/daily-closing', [DailyClosingController::class, 'index'])->name('daily-closing.index');
                Route::post('/daily-closing/shifts/open', [DailyClosingController::class, 'openShift'])->name('daily-closing.shifts.open');
                Route::post('/daily-closing/shifts/{cashierShift}/close', [DailyClosingController::class, 'closeShift'])->name('daily-closing.shifts.close');
                Route::post('/daily-closing/finalize', [DailyClosingController::class, 'finalize'])->name('daily-closing.finalize');
            });

            Route::post('/daily-closing/{dailyClosing}/approve', [DailyClosingController::class, 'approve'])
                ->middleware('permission:daily_closing.approve')
                ->name('daily-closing.approve');
            Route::post('/daily-closing/{dailyClosing}/reopen', [DailyClosingController::class, 'reopen'])
                ->middleware('permission:daily_closing.reopen')
                ->name('daily-closing.reopen');

            Route::middleware('permission:reports.view')->group(function (): void {
                Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
                Route::get('/reports/export', [ReportController::class, 'export'])->name('reports.export');
            });

            Route::middleware('permission:accounting.manage')->group(function (): void {
                Route::get('/accounting', [AccountingController::class, 'index'])->name('accounting.index');
                Route::post('/accounting/accounts', [AccountingController::class, 'storeAccount'])->name('accounting.accounts.store');
                Route::get('/accounting/expenses', [ExpenseController::class, 'index'])->name('accounting.expenses.index');
                Route::post('/accounting/expenses', [ExpenseController::class, 'store'])->name('accounting.expenses.store');
                Route::post('/accounting/expenses/{expense}/reverse', [ExpenseController::class, 'reverse'])->name('accounting.expenses.reverse');
                Route::post('/accounting/adjustments', [AccountingAdjustmentController::class, 'store'])->name('accounting.adjustments.store');
                Route::post('/accounting/adjustments/{accountingAdjustment}/reverse', [AccountingAdjustmentController::class, 'reverse'])->name('accounting.adjustments.reverse');
            });

            Route::get('/settings', [PharmacySettingsController::class, 'edit'])
                ->middleware('permission:settings.manage')
                ->name('settings.edit');
            Route::put('/settings', [PharmacySettingsController::class, 'update'])
                ->middleware('permission:settings.manage')
                ->name('settings.update');
        });
    });
});
