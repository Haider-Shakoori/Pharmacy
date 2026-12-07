# Cross-contract licensing regression fixture

This fixture exercises the dormant PHP publication, issuer, channel and runtime contracts as one explicit composition. The test acts as the trusted adapter and supplies synthetic approval and tenant acknowledgements; it does not implement the missing publication persistence or client integration. It uses a real, ephemeral Ed25519 key and never loads project keys or a database.

The fixture verifies that a staged or tenant-installed shadow has no active policy; an activated publication retains its identity and revision through signing; the device channel must match the reviewed policy; runtime writes need an authenticated, permitted user and a valid time window; at exact term expiry the policy is read-only; and an earlier trial lease cutoff requires verification rather than treating the subscription as expired. PHP coverage only: no live tenant, deployed endpoint, Windows, LAN or mobile runtime is verified.

## 2026-12-08 integration verification checkpoint

Earlier Windows commit df773b5 passed desktop-ci (162 unit and 98 integration tests; build succeeded) and Windows licensing rehearsal. This is not evidence for the subsequent Windows update UI head 43f62df, whose desktop-ci was queued at inspection.

Laravel CI on 21a71dd (run 47918333614, job 146974240823) reported 542 passed, 2 failed, 2 skipped and 2,857 assertions. The hosted successor/lifecycle fixture hit HTTP 429 on a repeated renewal, and the CLI rollback rejection assertion unexpectedly returned exit 0. Commit 4be4ce8 starts a new simulated throttle window in the fixture while preserving production middleware, and uses actual Artisan exit-code and output assertions for release verification. These corrections are pending CI and the CLI failure's root cause is not conclusively established.

Flutter Windows CI on 21a71dd failed at formatting before analysis/tests. Applied exact formatter patches from the earlier Android CI log (job 146965364827) to 14 matching files in 3dc442b, 6d88dc6 and 45ef0e5. Three changed files were deliberately excluded from automatic patching; cf00d5c formats those current sources without reverting the integer clock fix or medicine API endpoints, and removes the unused worker import. Remaining Dart lint/format checks, new release-integrity code, and final test execution require fresh CI; no Flutter SDK was available in the local working environment.

No build gates were disabled, no production deployments or customer data changes were performed. Batch 14 remains open until current exact revisions pass all required workflows, including cross-platform real-device and migration evidence where applicable.
