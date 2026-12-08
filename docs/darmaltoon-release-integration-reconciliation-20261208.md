# Darmaltoon release integration reconciliation — 2026-12-08

Status: source-tree preflight complete; integration and release acceptance open. Do not merge or deploy this record as a release.

## Pinned revisions

- Licensing baseline: 22f24c68db2d162f56370ec404af9e90306c154b (source tree identical to PR #131 e28a3d6372981bbfa9223f911ae96c1142864ff9).
- Mobile PR #132: e9aabc5716d1be0b9e81e8e52f65f84d732547e7.
- Multi-Branch backend PR #133: 90e594ac61204e7ee8658af94deabad731088a7c.
- Desktop Multi-Branch PR #81: separate workstream; do not overwrite or merge its ongoing changes.

## Three-way tree comparison

Blob identity and file modes, including absent paths, were compared using complete recursive trees (not textual merge conflict detection).

| Candidate | Common ancestor | Incoming-only | Baseline-only | Both changed identically | Both changed differently |
| --- | --- | ---: | ---: | ---: | ---: |
| #132 | 7b37142c4ad4533372e6180c1ed20396e4eeee63 | 257 | 94 | 1 | 25 |
| #133 | 30e005f9bcbe4a539851147a086f49b80c96d41e | 65 | 378 | 0 | 11 |

Against main 30e005f, #132 and #133 contain 46 identical changed paths, 21 differently changed shared paths, 510 mobile-only and nine multi-branch-only paths. Eleven paths have distinct changes in all three candidates. Do not treat differing blobs as proven Git textual conflicts.

### All eleven three-way review paths

- .github/workflows/ci.yml
- app/Http/Controllers/Api/MobileSyncPushController.php
- app/Http/Controllers/Pharmacy/InventoryLocationController.php
- app/Http/Controllers/Pharmacy/UserController.php
- app/Services/Access/RbacProvisioner.php
- app/Services/Mobile/MobileSyncPushService.php
- resources/views/pharmacy/inventory/locations.blade.php
- routes/api.php
- routes/tenant.php
- tests/Feature/Desktop/DesktopSyncApiTest.php
- tests/Feature/Mobile/MobileSyncApiTest.php

### Mobile-specific review

Review UAT workflow, MobileAccessService, ReleasedMobileAccessService, TrialProvisioner, app.dart, mobile registration client/repository/card, offline lease authorizer/verifier, released mobile clock/protocol/verification worker, sync engine/transport, medicine registration and duplicate preflight, app shell, protocol/worker tests and standalone device activation API tests. Retain current signed-lease authority, release scopes and legacy behavior, as well as standalone mobile features. Do not use blanket ours/theirs resolutions.

### Desktop-specific preservation

Preserve DesktopBatchImportApprovalController, DesktopBatchImportApprovals, DesktopBranchInventoryAdjustment, the desktop batch-import-approval migration and DesktopBranchAdjustmentSyncTest. Review the other differing shared paths, including desktop sync push, mobile sync pull, POS service, pharmacy config, desktop session tests, desktop branch reads, web branch middleware, provisioning and branch sync gateway. Preserve both signed approval scope and licensed channel boundaries.

## Ordered gates

1. Keep existing source branches unchanged. Codex completes PR #132 failure fixes and PR #133/#81 paired implementation. Refresh all pinned heads, tree comparisons and exact-head CI before source integration.
2. Reconcile Multi-Branch backend against the licensing baseline, then reconcile mobile against the result; validate all shared paths and deduplicate overlapping migrations by identity and semantics. Never infer compatibility merely from non-overlapping paths. Keep new policy and approval flags default-off; no automatic data transfer.
3. Verify desktop licensing and branch candidate contracts together, including signed approvals, scope and device binding, retries, quota and offline/LAN behavior. Review unrelated client hotfix ancestry separately; do not include deferred POS work.
4. Run exact-head integrated automated regression gates, then practical tests once all development is complete. Signed artifacts, migration/restore rehearsal and production approval remain separate gates.
5. No production edits, migrations, policy activation, customer changes, releases or signing purchases authorized by this document.

Known blocker: PR #132's observed head has failing CI. PR #133 is a draft with outstanding paired desktop gates. Prior green licensing workflows are historical evidence, not proof of a new integration candidate. No source merges or builds were initiated in this preflight.
