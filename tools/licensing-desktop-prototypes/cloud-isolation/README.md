# Batch 9 Desktop cloud isolation policy contract

An isolated, dependency-free .NET 8 policy and console harness. No WPF project or production installer includes it. No code starts or stops services, sends requests, writes outbox entries, or runs updates.

Desktop Only permits local operations, LAN when an allowance is present, a distinct licensing-metadata lane, and an optional, separately verified release envelope only with the update preference enabled. Operational egress, outbox, sync, cloud account management, cloud backup and cloud notifications always deny. Separate verified scope and explicit operational consent are required for connected installations; cloud account, backup and notification channels also require their specific grants. Legacy delegation must invoke the existing behavior and is not a permission. An unverified new installation can request only activation/verification using licensed metadata; server checks remain authoritative.

A future trusted adapter must validate the licensing schema and signatures, permissions, identities and tenant binding, and constrain payloads by typed DTO validation before calling this policy. All information here is explicit and supplied by trusted callers; this code does not inspect payload bytes, signatures, feature flags, consent storage, network destinations, or existing subscriptions. App update requests must have their own verified manifest and approved origin, separate from data sync. LAN is not an internet egress designation; keep peer authorization and connection-scope controls in the LAN implementation. Edition migration must never infer consent or erase pending data.

When the December Windows source is recovered, cover UI state, hosted/background workers, timers, conflict management, outbox generation, every operational transport and persisted records. Then test with a clean installation and capture local-versus-external network traffic on Windows; this fixture does not prove Standalone emits no operational data.

Run, in a development environment with the .NET 8 SDK already available:

```sh
dotnet run --project tests/DesktopCloudIsolation.ContractTests.csproj
```
