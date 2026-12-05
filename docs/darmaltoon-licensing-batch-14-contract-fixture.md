# Cross-contract licensing regression fixture

This fixture exercises the dormant PHP publication, issuer, channel and runtime contracts as one explicit composition. The test acts as the trusted adapter and supplies synthetic approval and tenant acknowledgements; it does not implement the missing publication persistence or client integration. It uses a real, ephemeral Ed25519 key and never loads project keys or a database.

The fixture verifies that a staged or tenant-installed shadow has no active policy; an activated publication retains its identity and revision through signing; the device channel must match the reviewed policy; runtime writes need an authenticated, permitted user and a valid time window; at exact term expiry the policy is read-only; and an earlier trial lease cutoff requires verification rather than treating the subscription as expired. PHP coverage only: no live tenant, deployed endpoint, Windows, LAN or mobile runtime is verified.
