# Active edition channels and signed device entitlements

A single policy method maps each edition to web, Windows, Android, iOS, desktop cloud sync and LAN-terminal access. The device issuer calls this same method and cannot mint offline credentials for web, sync or LAN directly. A LAN terminal requires a positive terminal allowance; a mobile edition can deliberately allow only one mobile platform.

The new verifier checks Ed25519 via the existing signature verifier, then compares exact canonical signed claims against the authorized active publication and expected activation, device and channel. It rejects stale revisions, changed scope or limits, duplicate or extra fields and tokens at or beyond expiry. Never supply a pending, shadow, observed-only or caller-selected policy as its trusted input. This is a draft building block, not enabled web/mobile/desktop channel enforcement or authority rollout.
