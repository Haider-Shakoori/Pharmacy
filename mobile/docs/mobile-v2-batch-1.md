# Darmaltoon Mobile 2.0 — Batch 1 foundation

Development branch: feature/mobile-ui-redesign-v2. Preserve application identifiers, existing launcher icons, registration, data, and API contracts. Current mobile theme is the source for the blue palette (#1557C0, #DDEAFF, #F4F7FC, #1B2A41). The existing Android launcher asset was visually inspected and contains the Darmaltoon D. Reuse it in the app header without changing the launcher itself. Website wordmark parity is not independently verified.

Existing architecture: Drift local storage, Riverpod providers, HTTP API, secure storage, registration and sync. DeploymentMode supports local server, cloud server and automatic route selection. The existing resolver returns offline when neither configured endpoint is reachable. A local-server mode is not proof of a fully independent, licensed offline installation. Verify initial provisioning, tenant-specific HTTPS endpoints, offline credentials and replay/idempotency in the integration batch. Do not modify production or change API contracts in Batch 1.

UI foundation: existing Material navigation animation, shared colors/spacing/button styles, reusable card and status, responsive content padding and module grid, explicit direction for English/Dari/Pashto. Connectivity banner reports the network link only, not server sync status. Keep original app icons and startup flow unmodified; the existing D icon is reused in the header.

Validation: dart format, flutter analyze and targeted flutter test; no APK/IPA build until final release. Test new components on narrow and RTL layouts. Do not claim tests pass unless executed.
