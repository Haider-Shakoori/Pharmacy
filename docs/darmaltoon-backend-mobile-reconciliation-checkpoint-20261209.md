# Backend/mobile reconciliation checkpoint — 2026-12-09

**Not a release candidate. Do not merge, deploy, migrate, or enable feature flags from this checkpoint.** The desktop combined candidate passed its CI independently.

## Pinned sources

- Rehearsal base: `e4d25c3311a7e9197558baaa97b1bef184a48b0e`
- Native parity: `6c2cc2e5ce57cf14557521c396ec504e4c2360a2`
- Client-priority web: `c9462f46cac36aff3c372e6fabb5b21793a85ffd`
- Licensing release tracker: `6a104999972b8f500a1f5eec02a111788543ba86`
- Desktop combined candidate: `873e8f37a1b4e3ad035c5b4df03b685930e93a9a`

## Staged changes

Exact Git blob comparison against the respective common ancestors identified 37 parity-only and 69 web-only file changes. These 106 paths were copied only where the target had no different changes; identical files were preserved. The original branches are unchanged. This is an ordinary checkpoint commit, not a merge commit: unintegrated source changes must remain visible to future reconciliation.

Prior CI: native mobile code at 491d79e passed Flutter mobile, Laravel and Flutter Windows build; latest native backend at 6c2cc2e passed 575 tests / 3337 assertions (two skipped) but failed PHP formatting. Desktop integrated 873e8f37 passed desktop-ci. Integrated backend/mobile CI is not established.

## Outstanding overlaps — native parity vs rehearsal (93)

- `.github/workflows/ci.yml`
- `.github/workflows/flutter-mobile-validation.yml`
- `.github/workflows/flutter-mobile.yml`
- `.github/workflows/flutter-windows.yml`
- `.github/workflows/uat.yml`
- `app/Http/Controllers/Api/DesktopSyncPushController.php`
- `app/Http/Controllers/Api/MobileMedicineCreateController.php`
- `app/Http/Controllers/Api/MobileSyncPullController.php`
- `app/Http/Controllers/Api/MobileSyncPushController.php`
- `app/Http/Controllers/Pharmacy/InventoryLocationController.php`
- `app/Models/CustomerSettlement.php`
- `app/Services/Desktop/DesktopAccessService.php`
- `app/Services/Inventory/HostedBranchProvisioner.php`
- `app/Services/Mobile/MobileAccessService.php`
- `app/Services/Mobile/MobileGoodsReceiptService.php`
- `app/Services/Mobile/MobileSyncPullService.php`
- `app/Services/Mobile/MobileSyncPushService.php`
- `app/Services/Mobile/ReleasedMobileAccessService.php`
- `app/Services/Sales/PosSaleService.php`
- `app/Services/Subscriptions/TrialProvisioner.php`
- `config/pharmacy.php`
- `mobile/lib/app/router.dart`
- `mobile/lib/core/auth/mobile_registration.dart`
- `mobile/lib/core/auth/mobile_registration_client.dart`
- `mobile/lib/core/auth/mobile_registration_repository.dart`
- `mobile/lib/core/database/local_database_scope.dart`
- `mobile/lib/core/licensing/offline_lease_authorizer.dart`
- `mobile/lib/core/licensing/offline_lease_verifier.dart`
- `mobile/lib/core/licensing/released_mobile_clock.dart`
- `mobile/lib/core/licensing/released_mobile_protocol.dart`
- `mobile/lib/core/licensing/released_mobile_verification_worker.dart`
- `mobile/lib/core/sync/mobile_sync_engine.dart`
- `mobile/lib/core/sync/mobile_sync_transport.dart`
- `mobile/lib/features/medicines/data/medicine_duplicate_preflight.dart`
- `mobile/lib/features/medicines/data/medicine_registration_api.dart`
- `mobile/lib/features/pos/data/offline_pos_catalog_repository.dart`
- `mobile/lib/features/pos/data/offline_pos_checkout_service.dart`
- `mobile/lib/features/pos/domain/offline_pos_models.dart`
- `mobile/lib/features/pos/presentation/offline_pos_panel.dart`
- `mobile/lib/features/purchasing/presentation/goods_receipt_worksheet.dart`
- `mobile/lib/features/registration/presentation/mobile_registration_card.dart`
- `mobile/lib/features/shell/presentation/app_shell.dart`
- `mobile/lib/main.dart`
- `mobile/pubspec.yaml`
- `mobile/test/core/auth/released_mobile_protocol_test.dart`
- `mobile/test/features/pos/offline_pos_catalog_repository_test.dart`
- `resources/views/pharmacy/inventory/locations.blade.php`
- `routes/api.php`
- `routes/tenant.php`
- `tests/Feature/Desktop/DesktopSessionApiTest.php`
- `tests/Feature/Desktop/DesktopSyncApiTest.php`
- `tests/Feature/Inventory/HostedBranchProvisionerTest.php`
- `tests/Feature/Licensing/StandaloneDeviceActivationApiTest.php`
- `tests/Feature/Mobile/MobileSyncApiTest.php`
- `.github/workflows/batch8-formatting-diagnostics.yml`
- `.github/workflows/darmaltoon-mobile-v2-release.yml`
- `app/Http/Controllers/Api/BranchScopeController.php`
- `app/Http/Controllers/Api/DesktopBranchReadController.php`
- `app/Http/Controllers/Api/MobileBranchOperationsController.php`
- `app/Http/Middleware/EnforceWebBranchScope.php`
- `app/Services/Branches/BranchProvisioningService.php`
- `app/Services/Branches/BranchRefundAllocator.php`
- `app/Services/Branches/BranchScopedMobileMutation.php`
- `app/Services/Branches/BranchSyncGateway.php`
- `app/Services/Branches/MobileBranchCommandService.php`
- `app/Services/Mobile/MobileStockTransferService.php`
- `mobile/lib/core/auth/connected_reauthentication.dart`
- `mobile/lib/core/branches/branch_command_policy.dart`
- `mobile/lib/core/branches/branch_operation_mutex.dart`
- `mobile/lib/core/branches/mobile_branch_command_journal.dart`
- `mobile/lib/core/branches/mobile_branch_grant_store.dart`
- `mobile/lib/core/branches/mobile_branch_pos_workspace.dart`
- `mobile/lib/core/branches/mobile_branch_read_workspace.dart`
- `mobile/lib/core/branches/mobile_branch_scope.dart`
- `mobile/lib/core/branches/mobile_branch_transfer_journal.dart`
- `mobile/lib/core/branches/mobile_offline_branch_grant.dart`
- `mobile/lib/core/sync/background_retry.dart`
- `mobile/lib/core/sync/background_sync.dart`
- `mobile/lib/core/sync/native_sync_lock.dart`
- `mobile/lib/features/branches/presentation/branch_operations_gate.dart`
- `mobile/lib/features/branches/presentation/branch_scope_preview.dart`
- `mobile/lib/features/branches/presentation/branch_transactions_screen.dart`
- `mobile/lib/features/registration/presentation/connected_login_page.dart`
- `mobile/lib/features/standalone/data/standalone_backup.dart`
- `mobile/lib/features/standalone/data/standalone_operations.dart`
- `mobile/lib/features/standalone/presentation/standalone_shell.dart`
- `mobile/lib/features/sync/application/foreground_sync.dart`
- `mobile/test/core/branches/mobile_offline_branch_grant_test.dart`
- `mobile/test/features/pos/pos_v2_widget_test.dart`
- `mobile/test/features/standalone/standalone_backup_test.dart`
- `mobile/test/features/standalone/standalone_operations_test.dart`
- `mobile/tool/release_candidate.sh`
- `tests/Unit/BranchRefundAllocatorTest.php`

## Outstanding overlaps — web vs staged rehearsal (26)

- `app/Http/Controllers/Pharmacy/GoodsReceiptController.php`
- `app/Http/Controllers/Pharmacy/InventoryController.php`
- `app/Http/Controllers/Pharmacy/InventoryLocationController.php`
- `app/Http/Controllers/Pharmacy/PosController.php`
- `app/Http/Controllers/Pharmacy/UserController.php`
- `app/Models/User.php`
- `app/Services/Access/RbacProvisioner.php`
- `app/Services/Accounting/ReverseAccountPayment.php`
- `app/Services/DailyClosing/DailyClosingService.php`
- `app/Services/Desktop/DesktopAccessService.php`
- `app/Services/Inventory/PostGoodsReceiptToInventory.php`
- `app/Services/Mobile/MobileAccessService.php`
- `app/Services/Mobile/MobileDeviceRegistrationService.php`
- `app/Services/Mobile/MobileSyncPullService.php`
- `app/Services/Sales/PosSaleService.php`
- `resources/views/pharmacy/inventory/index.blade.php`
- `resources/views/pharmacy/inventory/locations.blade.php`
- `resources/views/pharmacy/partials/mobile-nav.blade.php`
- `resources/views/pharmacy/partials/sidebar.blade.php`
- `resources/views/pharmacy/pos/index.blade.php`
- `resources/views/pharmacy/settings/edit.blade.php`
- `routes/tenant.php`
- `tests/Feature/Desktop/DesktopSyncApiTest.php`
- `tests/Feature/Mobile/MobileSyncApiTest.php`
- `app/Http/Middleware/EnforceWebBranchScope.php`
- `app/Services/Purchasing/RecordPurchaseReturn.php`

The overlap lists are comparisons, not a count of textual merge conflicts; some paths appear in both. Reconcile each against the pinned versions, preserving web-managed assignments, signed branch grants, scoped receipts and cursors, idempotent accounting, standalone isolation, licensing entitlements, and all newly deployed web behavior. Never choose a whole side for shared security-critical files without reviewing the delta.

## Required gates

1. Finish source reconciliation, including the recent deployed web changes and branch-management contracts; confirm exact source identities and versioned command compatibility.
2. Review native completion contract, grant revocation, LAN and offline transaction recovery, branch isolation, and licensing feature switches. Keep new native server flags disabled by default.
3. Run all GitHub Actions regression, formatting, security, contract, disposable MySQL, Windows and mobile compile gates. Do not weaken or skip checks to obtain a green result.
4. Complete practical testing and release packaging only after code integration is green. Production deployment requires explicit approval.

No production, VPS, cPanel, or customer database changes were made.

## 2026-12-09 schema and mobile contract checkpoint

- First integrated CI exposed duplicate branch_user creation from the independently developed web and native migrations. Both migrations now preserve the shared pivot and backfill existing restricted modes without widening access; rollback retains the shared data. Fresh-tenant and upgrade/rollback regression coverage added; no production migration executed.
- Web user controller and branch assignment model now use the quota-protected writer for atomic role and branch changes; native assignment writes maintain both representations. Web route permission and controller reconciliation remains open.
- Reviewed mobile command policy, transfer read scope, registration capability fields, command journal and transport are reconciled against pinned sources. Preserved the rehearsal's released-protocol standalone-token condition and standalone transport rejection instead of copying weaker alternatives.
- Exact Flutter formatting correction applied to the rehearsal catalog repository. Further POS parity and CI are open.
- Latest implementation commit before this tracker update: `29671c3aabd57ea6f9e46a534f52a2dff1d190ef`.

The original overlap lists above remain an audit inventory, not an updated unresolved count. This checkpoint is still not a release candidate.

## Integrated CI and security checkpoint

- Backend full regression, formatting, Composer audit and production frontend build passed at `ba6bf52272df8854f5713483bbec36261b43f6d7` (run 48162377194): 627 passed, 4087 assertions, 2 skipped; separate route tests 4 passed. Branch permission and assignment-gate changes subsequently passed CI at `e563734ae339bcc111caeedcd1ddac09183ead42` (48162738268).
- Integrated mobile CI and Flutter Windows build passed at `f1bb32d791c148cbeba1539886af28970b79e1f4` (48160804548, 48160804718). Integrated WPF desktop CI passed at `873e8f37a1b4e3ad035c5b4df03b685930e93a9a` (48149980197).
- Corrected the inconsistent branch assignment draft service so it writes only drafts, with explicit branch assignment permissions. HTTP and direct service regressions now assert that a draft does not change the effective branch scope; fresh CI pending.
- Workflow checkpoint `8a1ac21357c1dfcabb56dc9e76d0f1adf9513fc6` adds the integration branch to dedicated disposable MySQL, cross-platform contract, compile-only Android/iOS, Flutter validation and web UAT triggers. Windows interoperability is pinned to the integrated WPF desktop revision rather than the prior rehearsal source. The ordinary backend, UAT, cross-platform and Flutter validation runs were observed in progress; MySQL and compile-only workflow execution must be confirmed separately. No release artifacts have been approved or published.
- Latest full source reconciliation is still open: the original overlap inventory is not a certification that all security-sensitive paths were reviewed. Check signed licensing, device replacement, grant lifecycle, native branch CSV and purchasing interoperability, and confirm exact-head automated gate results before practical tests.

No production changes, release signing, feature activation or migrations are authorized by this checkpoint.
