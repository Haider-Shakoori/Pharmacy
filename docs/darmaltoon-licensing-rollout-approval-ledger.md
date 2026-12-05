# Initial rollout approval ledger

An unregistered, central-only adapter for the **first** rollout approval. The authenticated authorizing workflow must verify independently that the actor is eligible to approve and deliberately reviewed this exact publication. This adapter does not authorize an actor, accept client approval input, infer approval from a staged snapshot/candidate/reference, or publish an entitlement. Do not register a route or use this as grant evidence.

The append operation locks business, subscription and candidate in that order. It rechecks the candidate and current staged policy, and persists one immutable record for that first rollout. The approval scope binds publication, tenant, subscription, revision, review digest, and plan digest. Only a currently valid whole-second window of at most 24 hours is accepted. A reused audit reference, existing subscription approval or attempted replacement fails without modifying history. Expiry does not delete records. The read rechecks the scope and current central staging and cannot return a stale or expired approval. The method does not revoke approvals, release fences, change effective policy, actuate a tenant writer or establish cross-store atomicity.

Use isolated central/tenant fixtures. Real administrator issuance, revocation/deny rules, authoritative active storage and deployment approval are separate.
