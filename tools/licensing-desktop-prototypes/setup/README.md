# Batch 8: Standalone setup contract (non-integrated)

This isolated .NET 10 state machine is not the Windows wizard and is not part of either existing application. It defines local state and navigation only. It never calls the network, provisions a cloud tenant, or accepts/persists passwords, license keys, or signed lease blobs. Pharmacy details remain local.

| Checkpoint | Required trusted operation before advancing |
| --- | --- |
| Initial activation | Existing license adapter verifies locally cached or newly returned signed lease, device binding, validity, and publication. Only explicit operational Desktop Only, Windows enabled, and Web/Mobile/desktop cloud sync disabled qualifies. |
| Pharmacy profile | Validate and store the local pharmacy name, optional location, and English, Dari or Pashto choice. |
| Local administrator | Local auth adapter stages a reference only; securely handle password input and hashes outside the checkpoint. |
| Local SQLite | Atomically initialize schema and persist the intended administrator before returning matching opaque database/admin references. |
| Optional starter catalog | Skip, or import the bundled catalog locally and report success only after the local transaction commits. No remote download is part of setup. |
| Complete | Resume the existing authentication/runtime-license guard. This state never grants dashboard access, and never demands the license key on a routine completed launch. |

## Adapter boundaries

- Never create license evidence from user input, from an unsigned checkpoint or from a staged policy. Source it only from the trusted existing verifier and signed published entitlement. Use the durable installation identifier from that verifier. Older or unknown checkpoint versions, mismatched installation, invalid saved profiles, and missing database evidence must enter an explicit recoverable error or repair path. They must not silently reinitialize, overwrite, or upload the pharmacy.
- Persist checkpoints atomically in local storage after confirmed local effects. On restart, reopen and verify the required SQLite and local administrator records before returning database evidence. Interrupted admin staging must be recoverable without ever storing a raw password in wizard state.
- `UseExistingLicenseGuard` is a routing instruction, not an operational grant; the runtime layer must authenticate users, handle expiry/read-only or revocation, and distinguish temporary offline verification from explicit rejection. An edition change or mismatch must not erase local records.
- Locale mappings to existing resource dictionaries, per-step idempotency, active-license verification, the SQLite transaction, DPAPI/credential store, import, WPF views, Windows updates and installer are outside this contract. Integrate only after the correct Desktop source is recovered. Verify Windows first-run/restart/upgrade, real signed grants and offline behavior, data-preserving recovery, translated RTL layout, and zero operational egress before marking Batch 8 complete.

Run the dependency-free contract checks on a .NET 10 SDK with no package downloads:

```sh
dotnet restore StandaloneSetup.ContractChecks.csproj --configfile NuGet.Config
dotnet run --no-restore --project StandaloneSetup.ContractChecks.csproj
```

These checks exercise an isolated pure contract; they do not run WPF, SQLite, activation transport, or Windows security integration.
