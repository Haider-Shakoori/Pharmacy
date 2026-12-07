# Device-platform binding and token compatibility

The existing activation transaction now locks the device row and refuses silent reassignment between Windows, Android and iOS. This includes reactivated devices, and a refused reassignment does not consume a one-time Windows key. A same-platform registration or renewal keeps existing behavior. Separate subscription allowances must not be inferred from a device identifier presented under another platform.

New signed mobile access tokens and refreshed offline leases include the registered mobile platform. Previously issued mobile tokens without the claim remain valid only for the active Android/iOS activation they already name. The mobile service rejects Windows activations and a mismatched supplied platform. Refresh rechecks the device, license, platform and tenant before issuing a new lease.

No policy is automatically published, no customer allowance or pricing changes, and no production deployment. This protects platform occupancy and audience but does not complete per-edition channel authorization, custom per-platform limits, independent LAN quotas or hardware binding.
