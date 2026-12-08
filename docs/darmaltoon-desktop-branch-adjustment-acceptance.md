# Desktop branch adjustment acceptance, v1

This contract is available only through the dormant desktop scoped adjustment handler; do not enable it before the Desktop verifier, durable pending store, and installed retry tests are ready. Mobile and unscoped legacy responses do not carry this proof.

A scope-checked `inventory.adjusted` using `branch_inventory_adjustment_v1` additionally sends:

- `database_instance_id`: nonzero UUID in hyphenated format. The server treats this as opaque client binding, not tenant or branch authorization. It is lowercased in the receipt.
- `original_payload_sha256`: SHA-256 of the exact UTF-8 bytes in the local pending store. Hex case is accepted on input and returned uppercase. The server does not receive or reproduce those original bytes; it binds the claimed digest to the server-validated command. The Desktop must independently rehash the saved bytes before acknowledgment.

The accepted result carries `acceptance_id` and `acceptance_receipt`. Verify the compact v1 Ed25519 receipt with the trusted platform public key, purpose `desktop_branch_adjustment_acceptance` and schema version 1. The signed claims bind that acceptance ID to the tenant, user, Windows activation and device; database instance, branch, location and exact server batch; operation and local IDs; original payload SHA-256; scope revision; server adjustment ID; and strict UTC epoch issue/expiry bounds. The maximum lifetime is five minutes or the remainder of the current desktop session, whichever is shorter.

An exact retry can obtain a fresh receipt with the same acceptance and adjustment IDs. A rejection is never a receipt; retain the pending data. A historical movement without an exact signed-protocol request fingerprint, including a legacy movement with the same operation key, cannot be retroactively acknowledged by this contract. Preserve it for reconciliation. The receipt authorizes recording an acknowledgment, not accessing another branch or posting another adjustment.
