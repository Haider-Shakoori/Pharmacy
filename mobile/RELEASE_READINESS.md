# Darmaltoon mobile release readiness

Development changes are kept on the feature branch until the final review. Do not build, deploy, merge or trigger manual CI while feature development is in progress.

## Development integration gates (before physical-device testing)

### Implemented development scope

- Dashboard visual hierarchy, low-stock/expiry alerts, POS offline status, and inventory status chips are implemented.
- English, Dari, and Pashto strings cover registration, scanner, OCR review, medicine registration, and pharmacist handoff flows.
- OCR is local-only, supports multiple local label images, rejects remote paths, and requires pharmacist confirmation before registration.
- Laravel mobile registration, trial registration, duplicate-check, and medicine-create contracts are covered by client tests and source compatibility audits.

These items are implementation status only; they do not replace physical-device or end-to-end acceptance evidence.

CI results are commit-specific and must be checked on the exact commit under review. These gates still need explicit integration evidence; do not mark them complete from CI alone.

- [ ] **Goods receiving:** Enqueue a receipt offline, replay the same idempotency key twice, confirm one server receipt and accepted acknowledgments, and confirm stock does not change before separate authorized inventory posting. Test over-receiving and permissions.
- [ ] **Offline POS:** Verify offline sale creation, batch/expiry stock allocation, duplicate push replay, and balanced payments across disconnect/reconnect.
- [ ] **Medicine registration:** Verify local draft and offline OCR handoff, duplicate medicine/barcode conflict, and eventual server sync without data loss.
- [ ] **Synchronization:** Exercise malformed, missing and duplicate acknowledgments, retryable errors, cursor loops, and interrupted pull recovery.
- [ ] **Authentication:** Verify tenant-scoped storage, token refresh failure, device revocation, lease expiration, and Local/Cloud fallback.
- [ ] **Localization:** Check English, Dari, Pashto, RTL layout and user-facing errors in all newly added flows.

Do not claim these tests have passed until their results are recorded. The receiving validator intentionally rejects bonus-only receipts; support for that case would require coordinated mobile and server business-rule changes.

## Native configuration

- Android application ID: `com.darmaltoon.businessos_pharmacy`.
- iOS bundle ID: `com.darmaltoon.businessosPharmacy`.
- Both platforms use the Darmaltoon icon assets sourced from the public Darmaltoon website.
- Android permits cleartext traffic to support private-LAN pharmacy servers. The Dart endpoint validator restricts unencrypted local endpoints to private-LAN hosts. This manifest setting is application-wide: review every network call for accidental public HTTP usage before production.
- iOS permits local networking via App Transport Security and provides camera, photo library and local network usage descriptions.
- Android desugaring is enabled for the local notification plugin.

## Android signing (only when release is approved)

Provide the following environment variables through a protected CI environment or secure local shell:

- `DARMALTOON_ANDROID_KEYSTORE` — absolute or project-relative keystore path
- `DARMALTOON_ANDROID_STORE_PASSWORD`
- `DARMALTOON_ANDROID_KEY_ALIAS`
- `DARMALTOON_ANDROID_KEY_PASSWORD`

Do not commit a keystore or signing passwords. Without all four variables, the Android release signing configuration is intentionally omitted. Never distribute an unsigned or debug-signed release.

## Reproducible unsigned Android verification build

The Flutter version and package constraints are defined by `mobile/pubspec.yaml`
and the repository workflow files. From the repository root, use a clean CI or
local checkout and run:

```powershell
Set-Location mobile
flutter --version
flutter pub get
dart run build_runner build --delete-conflicting-outputs
flutter analyze
flutter test
flutter build apk --release --no-tree-shake-icons
```

The current app version is `0.1.0+1`; Flutter passes its version name and code
to Android `versionName` and `versionCode`. With no signing environment
variables, Gradle intentionally leaves the release APK unsigned. The expected
verification output is:
`mobile/build/app/outputs/flutter-apk/app-release.apk`.

This output is for local/CI verification only. Do not upload or distribute it,
and do not commit the generated `build/`, `.dart_tool/`, APK, or signing files.

## iOS signing (only when release is approved)

Configure an Apple Developer team, bundle identifier, provisioning profile and signing certificate in the protected macOS build environment. No Apple credentials or provisioning profiles belong in Git.

## Final verification gate — deferred until development completion

1. Review the final branch diff and dependencies.
2. Run Flutter dependency resolution and static analysis.
3. Run all Dart unit/widget tests, including registration, offline POS, purchasing, and synchronization.
4. Verify Android and iOS plugin registration, notifications, scanner, OCR, printer and photo permissions on physical devices.
5. Test registration against a test pharmacy tenant, LAN fallback, token refresh, lease expiry, offline operation and sync conflict recovery.
6. Confirm the Android release signing configuration and iOS provisioning without exposing secrets.
7. Only after explicit approval, run CI and produce Android/iOS artifacts; then review and merge the PR.

No release readiness or successful build is claimed by this checklist.
