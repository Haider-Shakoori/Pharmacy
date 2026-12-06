# Multi-Branch Management 2.0

## Batch 1 — foundation
One tenant owns all branches and stock locations. Existing main branch counts toward the plan limit; inactive branches count as well. Branch creation locks the central subscription and plan, then the tenant's existing MAIN branch and branch rows, checks quota, and atomically creates a branch and its main stock location. The existing tenant-wide default is preserved. Existing customers and records are not changed. No commercial pricing changes.

Tenant migration adds branch_user and a branch_access_mode column (all by default, preserving legacy behavior). BranchAssignmentService saves draft assignments, checks the actor's tenant-local user-management authority, validates active branch identifiers and disallows self-restriction. BranchAccessPolicy is a reusable tenant-context query and authorization helper. Callers must obtain actor and target users from the active authenticated tenant context, not accept cross-tenant User objects. Missing or inactive assignments fail closed within that helper. This is intentionally NOT active authorization across the application; no assignment-editing route or UI is exposed in this batch. Existing endpoints do not yet use this policy.

## Subsequent batches and acceptance gates
2. Web branch context and enforced access: owner-wide versus branch-assigned permissions, users/roles, branch selector, inventory, sales, purchases, returns, daily closing, safe, accounting, alerts, reports and export/receipt routes. Test direct URL and foreign resource attacks. Do not enable draft assignment writes for customer use until all paths are covered.
3. Inter-branch transfer lifecycle: request, approve, dispatch, receive, cancel, in-transit quantities; atomic exact decimal movements, lot/expiry/cost preservation, audit and idempotency, partial receipts and discrepancy handling.
4. Branch financial reporting: branch revenue, COGS, gross profit, expenses, credit, cash and valuation; consolidated owner reports without double-counting transfers. Shared customer/supplier ledger policy to be explicitly defined.
5. Mobile and desktop parity: signed branch entitlements, server validation of push and pull, branch-scoped cursor/cache handling, offline authorization/expiry, safe outbox behavior when permissions change, standalone/LAN distinction, branch switch and localized UI.
6. Integration and release: reconcile with licensing-v2 quotas and rollout controls, merge with updated mobile/desktop development; tenant migrations on disposable staging data first, concurrent quota tests on production database engine, end-to-end access/transfer and offline reconciliation tests, rollback/backup plan. No production deployment until approved.

Batch 1 is based independently on main rather than the unmerged licensing or mobile redesign branches. Their work must be integrated and regression-tested before release. The draft policy is not a claim of full multi-branch isolation.
