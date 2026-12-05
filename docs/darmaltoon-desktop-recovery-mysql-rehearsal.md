# Concurrent recovery rehearsal

The separate MySQL 8.4 CI job creates a fresh disposable loopback database with no customer data. Two PHP processes run the actual recovery authority against the exact same reviewed request. The first holds its central transaction while the second attempts issuance and is blocked by InnoDB. Once the first commits, the second retries and must read the same signed bytes with a signer that deliberately cannot sign. Exactly one recovery revision may exist.

The test contains explicit database identity and empty-schema guards. It changes no production integration and does not establish broad production lock-order compatibility or cover real Windows customer installations.
