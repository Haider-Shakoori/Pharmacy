# Darmaltoon 2.0.1 release gate

The 2.0.0 physical-device feedback identified a gap between widget tests and installed-app behavior. The corrective release has a mandatory automated gate: all Flutter unit/widget tests, full Laravel unit/feature suite, apex domain routing test, Android emulator runtime test and iOS simulator runtime test must pass before either unsigned release-candidate package is compiled. There is no continue-on-error or skipped-test fallback.

The native runtime test exercises the real application router, native secure storage, signed test lease, persistent SQLite database, offline login, cart preservation during registration refresh, two-medicine AFN 60 checkout, stock deduction, pending outbox persistence, database reopening and renewed startup login. Synthetic records and an offline network override prevent writing to real pharmacies. Simulator tests do not prove actual cloud authentication or physical hardware reliability. The existing mock-transport tests cover accepted acknowledgments, retries, duplicate prevention and partial synchronization.

## Physical/staging acceptance before customer distribution

- Install a correctly signed candidate over the previous installation, retaining the same bundle identity and signing identity. Verify keychain and database migration, existing pending/rejected transactions, first activation and subsequent login. Use a disposable QA tenant and device backups.
- Verify online and offline login with correct and wrong credentials, expired and revoked lease, reconnect, clock rollback, and app termination/relaunch.
- Complete cash, bank/mobile, split and permitted credit sales; verify invoice, receipt, stock, outbox, server acknowledgment, and reports exactly once, including interruption and retry. Test the actual iPhone null-value failure and repeated dashboard flashing.
- Test real web/desktop/mobile push and pull on an isolated staging tenant, including older server capability compatibility, concurrent writes, LAN TLS authorization, daily closing, payments and reversals, supplier returns and transfers.
- Verify native camera/barcode/OCR, receipt printer, network changes, all three languages and narrow screens. Verify the configured standalone signing public key and standalone transactions on real devices.
- Verify safe backup/recovery and device replacement before any standalone production use. Existing limitations in the Batch 9 completion document remain; do not distribute a standalone edition before recovery is validated.
- Confirm correct signing credentials, device/platform acceptance evidence, and production migration/backup approval before any customer release.

The workflow produces unsigned QA artifacts only; no deployment or public release is authorized by a green CI result. Production/customer distribution remains blocked until the remaining physical/staging checks are recorded.

## Android release plugin registration

Both native runtime acceptance jobs passed on commit e10be08. Android release compilation failed because an earlier pub get generated a debug plugin registrant containing integration_test, while --no-pub skipped the Flutter release-mode tooling regeneration. The release build now explicitly enables pub/tooling regeneration, enforces the dependency lockfile, rejects manifest/lockfile drift, and asserts that the generated Java registrant contains no integration_test reference. The integration test dependency and all runtime gates remain enabled. No generated registrant is committed and no Flutter SDK or Gradle dependency is patched.

## 2.0.2 existing-installation reauthentication correction

Physical-device feedback showed that successful online authentication could be rejected if a license renewal or recovered installation produced a different activation/device identity. The corrected flow requires a server-authenticated registration for the exact original tenant and user, and the returned device ID must match the requested installation. It updates only registration and credential-verifier storage. The existing tenant database and pending outbox are not cleared or remapped. Other pharmacies/users are still rejected. Tests cover changed activation/device IDs, cross-tenant/user rejection, mismatched returned device, new credentials, and preservation of pending sales. Both native acceptance jobs now also exercise reauthentication on a reopened app using synthetic server-response fixtures and real platform storage. This does not replace actual server/device acceptance.
