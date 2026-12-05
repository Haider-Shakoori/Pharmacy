# Device-key proof contract

Dormant server-side foundation only. No route, database or client changes are included.

- Generate and persist a server-created challenge with a 128-bit identifier, a separate 256-bit nonce, issue and expiration timestamps, and a short lifetime (90 seconds by default, at most 180 seconds). The versioned JSON bytes returned by the server are the signing input, not a reconstructed client-controlled document.
- Bind intent, tenant ID, activation ID, device ID, platform, algorithm and the public-key digest. Ed25519 uses a 32-byte raw public key and 64-byte detached signature. ECDSA uses P-256 SPKI public PEM and a SHA-256/DER signature. The server-side digest is a public-key identifier, not a hardware fingerprint.
- Future endpoints must authenticate and authorize the request before issuance; determine the context, activation and expected key from authorized server state; reject revoked, replaced, or unbound activations. For initial registration, bind an authenticated enrollment session to the candidate key separately and atomically record it; no client-supplied key may replace the active record during refresh.
- Persist every issued challenge before returning its signing bytes and hydrate only from server-owned storage. Implement atomic compare-and-consume of the exact persisted record and unused state, with the same transaction for enrollment/entitlement state changes. Propagate consumer failure; do not substitute local memory, assume a DB lock, or issue a token before commit. Include expiry cleanup and rate limits in integration.
- P-256 can represent a public key from future TPM-backed Windows storage; this protocol proves possession only. It performs no attestation, hardware-key creation, storage or platform-specific capability checks.
