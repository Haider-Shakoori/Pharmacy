# Mobile redesign — Batch 9 integration checkpoint

Implemented in the feature branch only. No production migrations, application deployment, APK or IPA builds have been performed.

## Standalone local authority

An owner can enroll an independent single-device AFN pharmacy, using a signed device-bound license issued with the existing subscription and activation policy. The issuer authenticates the pharmacy owner; the app uses the trusted Ed25519 public key compiled into the app via DARMALTOON_OFFLINE_PUBLIC_KEY_B64. Supply only the public key at release build time, never the private signing key. Missing trust configuration fails closed.

Issue a license on the authorized licensing server using the installation UUID shown by the mobile app:

    php artisan pharmacy:issue-mobile-standalone INSTALLATION_UUID --platform=android

The command prompts for the owner's license and credentials. Deliver the signed package securely to the owner. Choose iOS as the platform where applicable. Activation and renewal require a valid underlying subscription; the package can be installed offline. Local password verification uses salted PBKDF2 and secure storage. It is not a cloud login or access token. Lease expiry blocks financial mutations; the existing initialized database remains readable after local authentication.

Standalone data is in a separate tenant/device/user namespace. It is authoritative locally, and is never enqueued for upload into a hybrid tenant. The current workflow supports local catalog/party/location setup, single-batch supplier receipts with unpaid invoices, cash/bank/mobile and credit POS, settlements and reversals, supplier credits against unpaid invoices, stock transfer, expired write-offs, shift reconciliation and day closing, journal inspection, stock/sales/account views. One owner and one device; not a multi-user or multi-device standalone system. This is basic inventory and accounting, not certification of clinical/prescription workflows. No automatic conversion/import into the cloud authority, encrypted database export/restore, multi-line supplier intake, full clinical feature parity or paid-invoice return refund flow is provided by this checkpoint. Validate recovery and these operational limitations before offering a production standalone edition.

## LAN authority

The platform administrator assigns the approved HTTPS origin for each tenant through PHARMACY_MOBILE_LAN_ORIGINS_JSON (JSON object mapping tenant IDs to origins). Set PHARMACY_MOBILE_LAN_SERVICE_ORIGIN on the authorized LAN API instance only. Configure trusted TLS and the existing license verification public key, and ensure the LAN server has the same authoritative tenant/user/license data and sync cursor identity. Do not use an independently writable database with the same hybrid tenant namespace; this change is token delegation, not a database replication or conflict-resolution service.

Refresh the mobile cloud session first to obtain a separate signed LAN token. Configure the exact approved origin in connection settings. Only sync API requests can carry that token; the normal cloud token is not sent to the distinct LAN origin. Renewal remains on the cloud, after which the app can use the LAN token until expiry. Invalid or expired tokens cannot authorize a delegated LAN request. The existing same-host TLS configuration remains supported.

## Supplier credit and day closing

Apply the new supplier_credit_notes tenant migration on staging before testing the capability. The mobile credit action selects exact invoice/supplier/receipt/batch provenance. It checks permissions, current business day, available stock and reviewed balance/value, and atomically posts the credit note, stock movement and balanced accounts-payable/inventory journal. Original invoice total is preserved; later payment uses the remaining due rather than recreating the pre-credit balance. Fully paid invoices and cash refunds require separate reconciliation. The older desktop supplier-return event is a separate legacy contract and still requires accounting remediation; do not treat the mobile correction as a replacement of that contract.

Native mobile day closing uses the existing authoritative close service and idempotent request receipt. It rejects open shifts and pending local synchronization. The operator must ensure all other devices are synchronized; the server cannot inspect disconnected device queues.

## Batch 9 final coding update

Standalone recovery now has an authenticated encrypted backup envelope (PBKDF2 + AES-GCM), schema/version metadata and pharmacy/device identity binding; credentials and signing material are never exported. Supplier returns reduce the outstanding invoice first and record any excess as a refund entry while reversing inventory and posting a balanced journal atomically. These are coding-complete; physical device replacement authorization, native file-picker UX, LAN interoperability and full regression/build verification remain Batch 10 release gates.

## Verification boundary

The isolated VPS automated tests exercise Laravel mobile, desktop API and pharmacy feature suites, Flutter analysis and unit/widget tests, including standalone local transactions, signed token routing, exact provenance and server idempotency. They are not physical Android/iOS/Windows cross-device acceptance tests. Before release, configure a test LAN server and a non-production tenant, provision the signed standalone license, then verify actual device switching, TLS, offline recovery, print/scan, pending-event replay, and concurrent web/desktop/mobile transactions. A production migration/deploy or app build must be separately authorized.
