# Batch 2: audited platform configuration writer

This component writes only the versioned entitlement template or snapshot column in the central database and a corresponding audit record. It deliberately does not update billing, status, deadlines, license keys/tokens, channel guards, or other customers. Nothing is applied to an existing device or client by this metadata. Existing plan prices and customer access are unaffected.

- The platform controller must verify actor permissions and require an affirmative confirmation for the operation. An active persisted platform admin is rechecked within the central transaction.
- The service accepts a complete candidate profile (the Batch 1 policy fields except the two versions). `preview` and `previewFromPlan` are read-only. Revisions displayed by preview are placeholders; read the persisted policy revision for optimistic concurrency.
- A writer requires the expected persisted revision, where zero means SQL NULL. Initial customer snapshots need explicit legacy opt-in. A plan edit never recalculates stored customer snapshots, and copying from a template produces a standalone snapshot.
- Write arguments accept one of the fixed audit reasons: `initial_configuration`, `contract_change`, `correction`. Identical revisions/content are a no-op, and stale revisions raise `EntitlementRevisionConflict`, including when retrying with old data.
- Until the downgrade workflow is implemented, existing snapshots cannot remove channels, sync or features, nor reduce resource or offline allowances. Support for staged upgrades is not permission to transfer pharmacy records. A future migration must separately require and record customer consent before uploading standalone data.
- The audit records only opaque actor/target IDs, revisions, editions, changed field names and an enumerated reason. No raw tokens, keys, policy payloads, credentials, or customer data are logged. Audit insert failure rolls back the metadata write.
- The append-only audit migration has no rewrite/backfill. Test it on approved central MySQL before deploy. Do not use its down migration on a populated production audit table without an approved export/retention plan.
