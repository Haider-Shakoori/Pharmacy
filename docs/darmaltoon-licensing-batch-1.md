# Batch 1: Unified entitlements foundation

This patch is additive and dormant. It does not enable an edition, affect a customer, change prices or expiry dates, issue licenses, modify routes, or enforce any new limit.

- `plans.entitlement_template`: nullable versioned JSON for a prospective contract.
- `subscriptions.entitlement_snapshot`: nullable versioned JSON containing the entire effective contract (including explicit customer overrides).
- SQL `NULL` on a subscription means legacy, never “inherit the latest plan”. Invalid/unknown stored JSON is not a legacy contract. The schema has no automatic backfill, default edition, or entitlement writer.
- `EntitlementResolver::provisionSnapshot()` validates a plan template plus overrides to create a complete snapshot; current customers do not adopt later edits automatically. A later audited writer must allocate monotonically increasing entitlement revisions, distinguish allowed templates from a live signed entitlement, and authorize customer updates.
- The edition matrix controls Web UI, Windows Desktop, and the Mobile API separately. `desktop_cloud_sync` controls Desktop operational-cloud replication only. Mobile Only keeps the Mobile API and mobile online/offline data convergence without granting Desktop or Web UI access. LAN requires Desktop and cannot cloud-sync unless separately entitled.
- All enabled desktop/mobile channels require device capacity (Mobile Only and Custom can offer Android, iOS or both; All-in-One requires both). Zero means unavailable, not unlimited. Windows, LAN, Android and iOS use separate allowances. New policies require at least one user slot for the owner. Zero branch allowance can disable additional branch management; storage does not yet count or reserve any resource. Offline verification capacity is a maximum seven-day policy for new snapshots; a later license issuer must also bound actual leases by payment/trial status, remaining subscription validity and the platform security policy.
- Existing billing models, licensing proof formats, validation, auth, sync, and subscription health stay unchanged. No migration has been run on production.

## Verification and rollback

Unit tests check the five editions, fixed and custom channel validation, separate device limits, invalid documents and isolation from plan changes. The feature test uses only an isolated SQLite in-memory database to verify exact legacy records survive migration and rollback when the new columns remain empty.

Have deployment automation check both central tables and columns before/after migration on an approved staging snapshot. MySQL DDL may commit per table; if one statement fails, inspect which columns exist before retrying. Check backup and lock/DDL behavior on the production engine before rollout. Roll back empty fields only; if populated, preserve/export snapshots first and roll back compatible application code without dropping entitlement records by default.
