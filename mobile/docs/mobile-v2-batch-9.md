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

## Extended integration (corrective continuation)

- Native full-credit sales require a synchronized sales cache and customer credit limit, plus explicit server capability and enabled pharmacy policy. Pending/rejected device credit allocations remain counted until reflected by server records; cash received is distinct from credit. Split credit is not implemented. The common server checkout now locks the cashier and customer and checks total outstanding AFN debt plus new credit against the limit; applies to web/desktop checkout too. Server may reject an offline credit sale if another device consumed the limit or policy changed.
- Automatic foreground sync in automatic connection mode responds to reconnect and resume, checks the queue every minute, and refreshes idle caches at most every five minutes. The database scope watches tenant identity rather than changing access tokens. It is not an OS background service.
- Online reversal uses the exact payment and party ID and accounting.manage; the existing server reversal transaction is authoritative. It does not automatically refund cash or initiate external bank/mobile transfers. Synchronize to see revised balances.
- Online cashier shifts use existing cash reconciliation, exact user/location or shift ID, business day validation and a migration-backed idempotency receipt. Web and native opening/closing serialize on cashier identity. Local pending/rejected events block mobile shift changes; staff must also reconcile other devices. Native finalization of the entire location business day is not added.
- Online stock transfer uses exact source batch, reviewed available quantity, two active stock locations, and inventory.manage + inventory.adjust. The source deduction and separate destination lot, two movements and balanced location inventory journal are atomic. Destination preserves acquisition cost and supplier/date provenance, and does not duplicate the original purchase received quantity. No local stock is changed until pull. Transfers are for active non-expired batches only; not an in-transit/shipping workflow.
- New tenant migrations: mobile_shift_request_receipts and mobile_stock_transfer_receipts. Capability flags for these operations are conditional on migration availability. Keep the previous backend/migration prerequisites from Batch 9. No production changes or package builds.
- Remaining: independent standalone local authority, secure enrollment of a distinct LAN server (not merely same-hostname HTTPS), complete supplier-return credit notes across desktop/web/mobile, native location-day finalization, and real cross-device/physical device verification. The existing desktop return handler is not repurposed because it changes invoice balance without a corresponding supplier credit-note ledger. Do not treat the batch as release-ready.

## Final coding update

Standalone backups now use a versioned authenticated PBKDF2/AES-GCM envelope bound to the pharmacy and device identity; plaintext credentials and signing keys are excluded. Standalone supplier returns now apply unpaid credit first and record excess paid-invoice refunds with inventory reversal and balanced journals. These are coding changes; file-picker polish, signed device-replacement issuance, LAN/device acceptance and full release verification remain Batch 10 gates.
