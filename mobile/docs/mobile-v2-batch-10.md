# Batch 10: release candidate and acceptance gate

Version 2.0.0+2 is the next candidate relative to the repository version 0.1.0+1. Confirm the installed and store build numbers before distribution. App identifiers and branded native assets are unchanged.

The dedicated GitHub Actions workflow runs Flutter analysis and all unit/widget tests, plus Laravel mobile/desktop/pharmacy feature suites, before one Android APK and one unsigned iOS IPA build. It preserves the checked-in native hosts, pins Flutter 3.47.5 and uses the tested pubspec lockfile. Each artifact contains a checksum and release metadata. No production deployment or signing occurs.

The GitHub repository variable DARMALTOON_OFFLINE_PUBLIC_KEY_B64 must contain the verified 32-byte Ed25519 public key from the licensing authority (base64). Never use the private key. When unset, the workflow explicitly labels the artifact as missing standalone enrollment support; no fake or generated production trust key is used.

## Release acceptance still required

- Install a separately signed test APK and iOS IPA on actual devices. Verify activation, expiry, login, RTL, accessibility, barcode/OCR, printer integration and offline transaction recovery.
- Provision a staging tenant and authorized TLS LAN endpoint; test mixed web/desktop/mobile writes, conflict reconciliation, replay, revocation and closing. LAN authorization does not implement multi-master replication.
- Exercise standalone recovery/backup and device replacement before storing real pharmacy records. Standalone remains owner/single-device only; paid-invoice refunds, legacy desktop return reconciliation, and complete standalone feature parity are not certified.
- Test migrations on a copy of production data and verify backups before any deployment. Never deploy this candidate or issue it to customers simply because CI passes.
- Obtain correct signing keys and platform distribution authorization; unsigned files cannot be installed normally.

This is an unsigned release candidate, not a production release.
