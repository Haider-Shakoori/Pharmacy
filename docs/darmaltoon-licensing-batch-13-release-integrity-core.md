# Batch 13 release integrity groundwork

Dormant verification components only. Apps and release pipelines do not call them. Proposed canonical signed JSON uses the declared field order, compact UTF-8 JSON with unescaped slashes, bounded bytes, and a detached Ed25519 release signature on the domain prefix followed by the exact manifest bytes. Pin a separate release **public** key through trusted application configuration, never using metadata or request inputs as trust roots. No signer or private key is included. Enforce exact approved product, platform, channel, and version. Scope any later channel selection to an authenticated release control path and maintain rollback protection independently.

The proposed URL is pinned to one explicit HTTPS download origin and canonical per-platform/per-channel artifact path. Nothing is fetched. Future adapters must explicitly verify the trusted origin during transfer, disallow unapproved redirects, verify size and SHA-256 on a protected local spool, and avoid any file replacement between verification and use. A parser result is not provenance: future release integration must use the signed verifier, not structural parsing alone.

Public RFC 8032 verification material exercises Ed25519 independently of the synthetic schema and artifact fixtures; there is no successful signed-manifest end-to-end release fixture in this patch. No Authenticode, key rotation or revocation, Windows executables/installers, iOS or Android store signing, obfuscation, trusted release version storage, update transport, or runtime update integration has been tested.

## 2026-12-08 release verification integration

The Laravel CLI now exposes `release:verify`, a local-only verification gate requiring the independently configured base64 Ed25519 public key `DARMALTOON_RELEASE_PUBLIC_KEY_B64`. It checks canonical signed manifest bytes, the explicit platform/channel/version, the pinned HTTPS artifact URL, local artifact filename/length/SHA-256, and a trusted minimum version. If a previously accepted version and digest are supplied from trusted release records, rollback and same-version replacement are rejected. This is not persistent anti-rollback state; the release operator must independently supply trusted inputs. Metadata reads are bounded and regular local files only. Verification never executes, fetches, publishes or installs a file. Use an isolated protected release workspace; verification does not prevent later replacement of an artifact by another process.

Example (after provisioning the independent release verification key in trusted configuration and independently establishing the approved target and minimum version):

```sh
php artisan release:verify manifest.json manifest.sig darmaltoon-2.0.5.exe \
  --platform=windows --channel=stable --version=2.0.5 --minimum-version=2.0.4
```

A feature test generates an ephemeral synthetic Ed25519 key in memory, signs a synthetic four-byte artifact manifest, and tests success plus tampering, wrong channel, rollback, same-version replacement and missing trust root. No production signing keys, real artifacts or private signing material were committed. Test execution is pending.

The existing Windows updater uses a separate RSA-PSS ZIP manifest and blocks elevated Windows apply plans in its CLI. It has not been converted to this new installer/mobile release format. Remaining: protected release signing workflow and immutable version ledger, client trust configuration and verification adapters, OS Authenticode and store signing, approved redirect-free transport and protected spool, end-to-end platform verification and key lifecycle. No release or production setting was changed.
