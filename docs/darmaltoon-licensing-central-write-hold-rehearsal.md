# Central write hold rehearsal

The isolated central hold checks the exact staged publication, current approval ledger and coordination reservation under the same central Business-to-Subscription lock used by rehearsed writes. No reservation alone blocks traffic. A committed hold blocks the protected callback for its subscription, not callbacks for other subscriptions. A hold does not activate entitlements, suppress reads, or expire automatically.

It is not wired to customer or Platform routes, has no release method, and does not certify a tenant hold or cross-database atomicity. The subsequent rehearsal must compare separately committed central and tenant evidence, fail closed if they disagree, and explicitly define authorised release and reconciliation. This initial draft proves central scope and exact evidence in synthetic SQLite; the tenant side has separate disposable InnoDB contention evidence.

The readback diagnostic distinguishes no hold, central-only, matching records, and conflict. It uses the write connections, reads the central record again after the tenant read, and rejects inconsistent scope or plan digest. Matching records are not proof of an atomic cross-store transition or authorization to promote. No hold is released or installed by the diagnostic.
