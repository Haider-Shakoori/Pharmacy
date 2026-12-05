# Opt-in LAN inventory adjustment commit protection

The normal LAN server can opt in to `BusinessOS:Licensing:InventoryAdjustmentCommitGuard` for inventory adjustments. Its absence or false value preserves the existing behavior. No other registration consumes this gate. Do not enable it on an installed system before approved staging validation. This does not change the POS code, other write paths, or activation behavior.

A permitted adjustment rechecks current authority immediately before its final explicit SQLite commit. The gate serializes admission against local authority changes. If it refuses, disposal rolls back the inventory adjustment header and line, stock balance and audit movement, queued sync event, and sequence allocation together. The opt-in path allocates the sequence inside this very same transaction; legacy allocation remains unchanged elsewhere. If admission succeeds, an atomic commit can finish even if the clock advances during the database call.

The existing LAN program maps expired, denied, and ambiguous licensing to distinct responses. The application integration test uses actual inventory services and a controlled refusal after staging writes, and Windows exercises the concrete LAN clock adapter separately. This is not proof of installed-server rollout or protection on unanalyzed write paths.
