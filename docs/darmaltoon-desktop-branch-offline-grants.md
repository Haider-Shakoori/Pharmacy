# Desktop branch offline grant (development only)

The authenticated branch catalog remains a preview by default. The disabled
`pharmacy.branch_management.desktop_offline_grants` switch must stay off until
native, LAN and offline expiry acceptance is complete. No production rollout
is implied by this contract.

When enabled, GET `/api/v1/desktop/access/branch-scope` accepts the existing
`desktop_access` bearer and optionally `X-Darmaltoon-Activation-Lease` containing
the same activation's signed Windows `offline_lease`. Both are sensitive;
exclude them from logs. The server rechecks the current session and computes
branch/location access from active tenant records. It never uses requested
branch IDs as authority. Its response adds `data.offline_grant` only when a
bounded valid scope can be signed.

The Ed25519 signed v1 envelope has purpose `desktop_branch_offline`; it binds
tenant, user (string), license and version, subscription, activation, device,
Windows platform, session version, mode, branch IDs, location IDs, the
location-to-branch map, operation permissions, scope revision, issue/expiry
epoch seconds and SHA-256 digests of the exact two source tokens. The grant
expires in at most 900 seconds, never later than either source credential or
the current subscription. It is not a login or API access token. Offline
validation cannot learn about server-side changes until reconnect or expiry.
The legacy endpoint uses signed activation/session credentials, not hardware
attestation. The branch-assignment preview remains separate from operational
local query authorization; do not grant access from unsigned preview fields.
