# Hosted rollout approval issuance (rehearsal)

This draft adds an unregistered, deny-by-default server service for the initial hosted rollout. Confirming the staged plan issues a bounded central audit record, not active policy or a fence.

* Resolve the actor through the platform session guard, not a request field or the tenant guard. Reject a remembered login and re-read the central active administrator under a lock in the ledger transaction.
* Require a dedicated ability for the exact tenant, subscription, publication and reviewed plan digest. No ability definition, route, UI, job, or command is installed. The only allow rule in this draft lives in synthetic tests.
* Use the ledger to revalidate the current candidate, scope and approval reference. Use server-derived timestamps and a 15-minute approval window. The approval ID is a correlation reference, not permission.
* Before staging integration, review the permission grant and revocation semantics, require a deliberate confirmation and recent reauthentication, and test the real session and permission middleware. Check the lock order and authorization against the target MySQL topology.
* An approval receipt and coordination reservation still cannot block traffic. A separately tested write fence and reconciliation are required before anything can become effective.
