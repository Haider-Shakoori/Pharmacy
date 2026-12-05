# Expired LAN archive grant issuance rehearsal

The unregistered PHP service issues the exact v1 Ed25519 envelope consumed by Desktop's test-only archive verifier. It requires an authenticated Platform session (not remembered login), an active administrator record, and an explicit Gate decision for the complete scope, lease fingerprint and fixed deadline. No default gate or route is wired. Its signing seed is supplied by the test harness only and must not match the online licensing authority.

The central transaction rechecks the tenant, subscription expiration, Windows license/version/activation and signed lease. Suspended, cancelled, active, revoked, mismatched or previously denied activations cannot get a grant. It makes no writes and does not alter activation, licensing or POS. The proof conveys only `reports.view`; it cannot authorize operational requests or extend a lease. A changed terminal, user, role, server or deadline needs a different review. The local archive still verifies current terminal and user eligibility independently.

Before any production use: a durable and auditable review/issuance record, recent Platform reauthentication, trusted terminal/user evidence, independent protected key provisioning and rotation, and Windows cross-runtime verification of the PHP-issued proof and post-expiry restart. A review digest by itself is not authorization.
