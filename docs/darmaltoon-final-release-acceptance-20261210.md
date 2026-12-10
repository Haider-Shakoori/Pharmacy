# Darmaltoon release acceptance — 2026-12-10

Decision: **NOT approved for production.** Evidence refers to exact revisions, not a deployed environment.

## Candidate evidence

| Component | Revision / GitHub Actions evidence | Observed status |
| --- | --- | --- |
| Unified backend/mobile | ae39be40f5a3a4f54c77bfd2fa2b56ea93c1e69c | All seven triggered workflows passed |
| Integrated release trust preflight | 89c2f199bc096d781975aaa6c7bd68397fe3e879 | Desktop contract 48478491254 and MySQL quota 48478491223 passed; other exact-head workflows pending at check |
| Windows runtime | 902384b4b3866ff024c07e03bb92c38f4c12dad2 | CI 48474356959 passed |
| Windows compile-only workflow | 4ac8f85db595c625c50259058b7114b5fd717585 | CI 48475637453 and three-installer unsigned rehearsal 48475637433 passed; no runtime code changes from the pinned Windows runtime |
| Native mobile compile-only branch | d3a7e30cb7476f212f3e0701b03d9166b9634cc3 | Run 48477811903: Android job succeeded; iOS job in final cleanup, not yet certified. This branch has an older application baseline and must be repeated on final unified source. |
| Accounting and pinned cross-platform interoperability | 574faeb19a3920c854461a5cb7950dacb7daebac | All five triggered workflows passed, including 48475505153 |

## Subscription channels (central platform contract)

| Edition | Web | Windows | Android/iOS | Desktop cloud replication |
| --- | --- | --- | --- | --- |
| Desktop Only | No | Yes | No | No |
| Web Only | Yes | No | No | No |
| Mobile Only | No | No | Yes, per OS quotas | No |
| All-in-One | Yes | Yes | Both required | Yes |
| Custom | Explicit policy | Explicit policy | Per OS quotas | Only if desktop and a cloud channel are permitted |

These are entitlement channels, not a promise that every device package or mode is operationally accepted. Active license, published policy, current user, branch, device and quota checks are separate. LAN terminals require desktop entitlement and positive LAN allowance. Standalone local operation must not sync pharmacy records; licensing verification is separate. Mobile-only API access is distinct from desktop cloud replication. Standalone mobile availability must be verified against its specific enrollment entitlement, not inferred from Desktop Only.

## Native deployment boundaries

- Windows Standalone, Main Server and Client Terminal packages compiled with synthetic keys. Verify clean install, in-place upgrade, local data retention and LAN authorization on disposable systems.
- Connected-online Windows is a separate, still gated, signed package and is not one of the three offline/LAN rehearsal installers.
- Mobile Android debug APK and unsigned iOS device app are compile-only, not a customer release or an IPA. No real signing material or artifacts are published by the rehearsal.
- Central branch assignment, quotas and policy publication remain authoritative; test denial, revision change and offline recovery for each released mode. Do not enable unaccepted connected mutations, legacy policy migration or unattended Windows updates.

## Final checklist (all unchecked gates block release)

- [ ] Latest unified source passes Laravel, Flutter, UAT, MySQL quota and contract workflows.
- [ ] Native Android/iOS compilation repeated against final unified source and recorded exact revision.
- [ ] Verify approved production signing identities and independent public pins, version floors, artifact digests, application identifiers, expiry and revocation behavior. No synthetic key distribution.
- [ ] Confirm production-only web changes are retained; review central/tenant migration plan, tested consistent backups and rollback boundaries.
- [ ] Practical acceptance: iPhone checkout/receipt crash, Android checkout, standalone backup restore, LAN main server/client, permission denial, branch switching, offline/online convergence, rejected/pending event recovery and upgrade from actual supported versions.
- [ ] Review default-off rollout gates individually; confirm actual environment only with separate read-only production authorization. Source defaults are not proof of deployed settings.
- [ ] Approve release versions and signed packages, including explicit connected Windows acceptance if it is to ship. Verify checksums and publisher on final bytes.
- [ ] Approve deployment, limited rollout, monitoring and rollback. No deployment, publication or production migration has occurred.

Refer to the native parity tracker and upgrade/data preservation gates for detailed test scope. Passing automated fixtures do not substitute for installed-device acceptance.
