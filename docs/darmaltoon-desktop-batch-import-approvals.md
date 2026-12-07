# Desktop exact batch import approvals

`pharmacy.branch_management.desktop_batch_import_approvals` is false by default.
This is Multi-Branch Batch 7; it does not change licensing policy or deploy a flag.

An active pharmacy-wide administrator (`users.manage`) with `inventory.adjust`
explicitly approves a new local batch mapping via
`POST /api/v1/desktop/branches/{branch}/batch-import-approvals`.
The request requires `confirmation=approve_exact_batch_mapping`, a stable UUID
`request_key`, exact local database/batch/medicine IDs, exact server batch/medicine
and stock-location IDs, the original scoped `remote_payload_json`, the normalized
Desktop `batch_content_json`, and optional opaque `cursor_before`.
`X-Darmaltoon-Branch-Scope` must equal the current revision.

The server verifies identities and every reviewed snapshot field; no natural-key
matching occurs. Remote and local JSON hashes are signed using the existing
Ed25519 v1 envelope under protocol `desktop_scoped_batch_approval_v1`. The local
content hash is computed by the server from the reviewed bytes, not accepted as
a caller-declared digest. The body uses exact PascalCase fields matching the
Desktop approval record. Tokens last at most five minutes and cannot outlive the
current session. Renewal retains signed issuance history.

`GET .../{sourceRecord}` revalidates current administrator permission, scope,
activation/device, and exact batch/medicine/location identities. It signs the
original approved snapshot again; it does not replace that snapshot with current
balances. This is necessary for duplicate-safe adjustment retry after a server
write succeeds and its response is lost. The importer separately demands an exact
match with current scoped inventory bytes before creating any local batch.

`POST .../{sourceRecord}/revoke` requires the current administrator permission,
is idempotent, and retains the original approval and all signed issuances. Reads
and approval-request replay are denied thereafter. No endpoint changes stock,
movements, purchases, outboxes, checkpoints, licenses or branch assignments.

The current explicit workflow binds the importing administrator as the actor.
It does not grant other actors permission to reuse that administrator's approval,
merge existing divergent local batches, or adopt legacy-cache identities.
Normal Desktop review UI and host startup integration remain separate release gates.
