# Desktop recovery authority rehearsal

The recovery authority requires an authenticated, non-remembered active Platform admin with the dedicated scoped ability and confirmation of the digest of all three exact envelopes. It locks the current tenant, business, active subscription, license and exact Windows activation and checks the latest matching recorded denial. Its intentionally conservative first scope does not allow trial or different-device recovery.

One new authorized operation signs and verifies the proof and records it encrypted at rest in the same central transaction as the revision. An exact retry by the same still-authorized actor with the same still-current scope returns the original verified proof bytes without re-signing or allocating again. A different command, expired proof, superseding denial or changed subscription fails closed; an expired proof needs explicit reconciliation. Raw lease or denial envelopes are not stored. Never log the proof or reuse the outbox as authentication.

The ability is only defined for the synthetic staging request and dedicated fixtures. The service cannot reactivate a subscription or clear any live client state. Production routing would require reviewed reauthentication, lock-order and concurrent delivery checks, retention and signing/key-rotation handling, real Desktop/LAN acceptance, and separate production approval. No production routes or migrations were run.

## Default-off staging route

The draft provides a private rehearsal route at `POST https://desktop-licensing-staging.darmaltoon.test/__staging/desktop-recovery`. It is absent from normal deployments. The controller repeats the environment, host, TLS and data-source checks at dispatch even when routes have been cached.

Use only a disposable, access-restricted installation with internal DNS, HTTPS, separate keys and a synthetic Platform admin and Windows activation. The route requires all of:

- `APP_ENV=staging`, `APP_DEBUG=false` and `PHARMACY_PLATFORM_DOMAIN=desktop-licensing-staging.darmaltoon.test`.
- `DESKTOP_RECOVERY_STAGING_ENABLED=true` and explicit `DESKTOP_RECOVERY_STAGING_ADMIN_ID`, `DESKTOP_RECOVERY_STAGING_TENANT_ID`, `DESKTOP_RECOVERY_STAGING_ACTIVATION_ID` and `DESKTOP_RECOVERY_STAGING_REVIEW_DIGEST` for the reviewed fixture.
- A central SQLite connection (`CENTRAL_DB_CONNECTION=sqlite`, `CENTRAL_DB_DATABASE` set to the absolute fixture path), with no connection URL or read/write replicas. The route accepts only a fresh synthetic database at `storage/app/private/desktop-recovery-staging.sqlite` (regular file, not a symlink) or the in-memory CI fixture. Do not copy a production database or any customer records into this file.
- An authenticated Platform session (not a remember-me session), a real session CSRF token, and the current Platform password on each attempt. The body is JSON, maximum 32 KiB. Do not put passwords or signed envelopes in URLs. Keep ingress access private and disable request/response body capture at the proxy, web server and APM before running the fixture. The app logs only a generic availability warning for unexpected issuance errors.
- The exact allowed actor, tenant, activation and review digest, plus validation of the signed envelopes and current activation by the recovery authority. The JSON body fields are `password`, `old_lease`, `denial`, `replacement`, `device` and `review_digest`.

Only the signed proof is returned on success, with no-store caching. The request is limited per source IP and per Platform account. After rehearsal disable the flag, rebuild any cached config/routes and delete the disposable installation under the staging operator's controls. This is not a production route or a production approval mechanism. Deployed ingress, real Windows/LAN acceptance and a reviewed production step-up policy are separate release gates.

## Disposable HTTPS and Windows verification

The dedicated GitHub Actions workflow runs a real Platform sign-in and recovery request over a loopback TLS listener with an ephemeral test certificate, a fresh SQLite fixture and a new signing key. It checks session rotation, guest and CSRF refusal, byte-identical retry, and one recorded recovery revision. Only the signed synthetic vector and its public key go to the second runner; the SQLite file, password, session and private keys are never uploaded.

On Windows, the pinned Desktop recovery verifier consumes the actual proof from the HTTPS run. The harness loads the disposable denied state through native DPAPI, rejects an invalid and an expired proof, applies the exact verified transition once, and rejects a stale replacement. Validation uses the recorded issuance window from the HTTPS run rather than relying on Windows runner queue timing. This does not launch the WPF application, change installed activation state, or deploy staging to a persistent host.
