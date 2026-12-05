# Desktop recovery authority rehearsal

The unregistered recovery authority requires an authenticated, non-remembered active Platform admin with the dedicated scoped ability and confirmation of the digest of all three exact envelopes. It locks the current tenant, business, active subscription, license and exact Windows activation and checks the latest matching recorded denial. Its intentionally conservative first scope does not allow trial or different-device recovery.

One new authorized operation signs and verifies the proof and records it encrypted at rest in the same central transaction as the revision. An exact retry by the same still-authorized actor with the same still-current scope returns the original verified proof bytes without re-signing or allocating again. A different command, expired proof, superseding denial or changed subscription fails closed; an expired proof needs explicit reconciliation. Raw lease or denial envelopes are not stored. Never log the proof or reuse the outbox as authentication.

The ability is not defined outside synthetic tests. The service cannot reactivate a subscription, deliver an HTTP reply, or clear any live client state. Production routing would require reviewed reauthentication, lock-order and concurrent delivery checks, retention and signing/key-rotation handling, real Desktop/LAN acceptance, and separate production approval. No production routes or migrations were run.

## Isolated HTTP rehearsal

The Feature test alone mounts a private fixture route in Laravel's test kernel. There is no web, API, or staging deployment. It uses a fresh SQLite memory database and disposable signing keys. The fixture requires the exact Platform session, a session CSRF token, the current Platform password on each call (including retries), and the existing exact-scope authorization and review digest. Tenant password confirmation and remembered sessions do not satisfy this requirement.

A success returns only the signed recovery proof with no-store caching. Rejected requests never echo the supplied envelopes or signed proof. Tests exercise guest and wrong-role refusal, CSRF, reauthentication, eligibility and expiration, and an exact retry with a disabled signer. The fixture is not the proposed production controller: rate limiting, redaction in request monitoring, secure credential handling, MFA/step-up policy, and real staging deployment remain separate review gates.
