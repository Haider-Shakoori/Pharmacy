# Initial tenant shadow receipt fixture

This development-only, unregistered adapter persists only an initial **shadow**, never an effective entitlement. It requires the initialized trusted tenant context, a current separately verified approval scoped to the exact rollout plan, a fresh tenant transaction, and a quota singleton still in legacy-null state. The tenant-local lock serializes competing first receipts. Exact repeats are idempotent; conflicts preserve history and require reconciliation. Existing quota and central records remain unchanged.

The fixtures use independent in-memory central and tenant databases and synthetic approval IDs. This is a single-store step, not a publication coordinator: the trusted approval reader, durable epochs/fences, the authoritative active provider, real MySQL rollout/rollback rehearsal, and application registration remain separate. Do not expose the method as a route or infer authorization from a receipt.
