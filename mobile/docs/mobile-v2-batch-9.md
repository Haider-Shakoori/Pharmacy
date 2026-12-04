# Batch 9 — mobile integration and synchronization

## Integration delivered

- Tenant cloud origin is bound to the registered HTTPS Darmaltoon endpoint. Authenticated synchronization and medicine requests reject redirects. LAN authentication uses the same enrolled HTTPS tenant hostname (split-horizon DNS). Arbitrary LAN addresses are not sent credentials. Cloud fallback is available in automatic mode.
- Sync is single-flight, refreshes and verifies the signed lease, checks registration identity before sending and applying snapshots, and processes bounded batches. Existing event types and desktop API contracts remain intact.
- A resumable, one-time local cursor replay backfills medicine metadata, customers and sales without deleting local rows or queued transactions.
- Mobile customer and supplier invoice payment requests use exact IDs, permission checks, the original business date and existing server accounting services. They remain requests until acknowledged and reconciled with server balances.
- Offline medicine creation requests use pharmacist approval, a persistent outbox, exact idempotency and server-side duplicate checks. Medicines become available only after server creation and pull. Existing online creation uses the same validation service.
- Full expired-batch write-off requests require a reason, permission, exact batch/location and current quantity. They use the existing inventory adjustment/ledger workflow. Server movement history is cached separately from local POS deductions.
- Session refresh includes optional capability flags, business date and subscription expiration. Older servers do not receive the new queued event types.
- Local database schema version 12 introduces request and movement tables. Existing schema migrations are preserved.

## Deployment requirements

Deploy the backend and run the new tenant migration before enabling queued medicine creation. Capability advertisement is conditional on the receipt table existing. Back up tenant databases and test an upgrade on staging. No production database migration or deployment is performed by this batch.

## Remaining scope and limitations

- This is licensed offline operation with server reconciliation, not a self-contained standalone pharmacy server. New catalog records, invoice payments and write-offs are not posted locally as authoritative transactions.
- Native credit sales, reversals, supplier returns with audited credit notes, shift closing and stock transfers remain outside this integration. Existing web workflows remain available. Rack/shelf mapping, label printing, Arabic-script OCR, and return-adjusted net profit reporting are not completed.
- Rejected requests are preserved and owner-scoped. After verifying on the server that the request was not posted, the original user can archive it from Sync Status; the payload remains in the local audit history. New requests against unresolved invoices or batches are blocked.
- The queued catalog brand reservation is retained for replay protection; reuse of a previously reserved brand requires administrative reconciliation.
- LAN server setup, certificate trust and real cross-device synchronization need staging/device verification. No pre-authenticated LAN discovery is provided. The device must trust its configured HTTPS LAN server.
- No APK/IPA build is included.

## Batch 9 corrective update

- Invoice payment capability v2 checks the reviewed outstanding balance under the server invoice lock. Existing pending v1 requests recover the reviewed balance from their original amount and expected remainder, without changing idempotency keys.
- Credential-bearing activation and sync requests reject redirects and untrusted origins. A manually entered LAN host cannot receive tenant credentials; separate LAN identity enrollment remains required for arbitrary LAN hosts.
- Mobile incremental sync replays the timestamp boundary at the start of completed streams, resumes unfinished pagination without rewinding, and continues other streams when a page budget is reached.
- Payment reversal updates the incremental cursor timestamp and marks reversed payments unavailable in the active-payment cache. Full ledger and reversal history remain on the web.
- Rejected request archival retains original payloads; it does not alter authoritative balances, stock or financial entries.
