# Darmaltoon candidate upgrade and data preservation gates

Status: source-review and synthetic CI rehearsal only. Not an approved deployment.

## Before upgrade
- Identify the exact installed version, edition, tenant, branch, device and database identity; do not switch mode or namespace as an incidental upgrade.
- Obtain a tested, access-controlled backup. Laravel: central database and all affected tenant databases, matching application release, encrypted configuration and required storage. Windows: use the supported consistent backup procedure, with writers quiesced and the LAN server stopped before any filesystem-level backup. Flutter: preserve the correct local database and authorized standalone backup; never clear application data, uninstall or reset secure storage as an upgrade step.
- Inventory pending, rejected and acknowledged outbox entries, retry metadata, branch journals, checkpoints, invoice/receipt counts, inventory quantities and financial totals. Use disposable test data for rehearsals; retain no customer records in CI.
- Keep prior installation and backup available; verify restore on an isolated target before accepting an upgrade.

## Migration review
- Laravel native CSV receipt and held invoice migrations create new tables; their down methods drop those tables. Do not run down migrations as a routine rollback after live writes. Use a compatible prior application or explicitly authorized consistent database restore and reconcile any intervening transactions.
- Flutter schema 13 adds prescription fields; the existing v12 fixture now also checks pending/rejected outbox entries, original idempotency keys, retry metadata, pull checkpoint and standalone journal preservation. This is a synthetic fixture, not proof for all old schemas or existing installations. No schema version change in this review.
- Windows initializer runs EF Core migrations; the installer intentionally retains ProgramData on uninstall. Existing smoke coverage seeds synthetic markers for database, network configuration and activation. A marker test is not a real populated database migration test. The compile-only rehearsal does not execute installers.
- Do not merge, move or delete retained branch workspaces merely because a new assignment revision exists. Preserve denied/rejected records for authorized reconciliation.

## Acceptance after upgrade
- Verify tenant/device identity, schema, licensing and branch access; compare counts, exact decimal balances, ledger debit/credit totals, inventory and original event keys.
- Confirm pending events can recover without duplicate postings; rejected events remain retained, not automatically reactivated.
- Test checkout, receipt recovery, purchasing, CSV, returns, cash closing, offline mode, reconnect and LAN access on disposable installations. Real iPhone/Android/Windows acceptance remains deferred.
- Confirm old signed license and update policy compatibility or approved replacement; signing pins are independent and must be approved. Never ship synthetic keys.
- If any migration, authorization or reconciliation check fails, stop writes and preserve evidence. Do not reset or reinitialize a database to make the test pass. Restore only under an approved recovery plan accounting for intervening sales and settlements.

No production migration, backup, restoration, signing or deployment was performed by this review.
