# Darmaltoon release acceptance — 2026-12-10

Decision: **NOT approved for production.** Evidence refers to exact revisions, not a deployed environment.

## Candidate evidence

| Component | Revision / GitHub Actions evidence | Observed status |
| --- | --- | --- |
| Unified backend/mobile | ae39be40f5a3a4f54c77bfd2fa2b56ea93c1e69c | All seven triggered workflows passed |
| Integrated release trust preflight | 89c2f199bc096d781975aaa6c7bd68397fe3e879 | Desktop contract 48478491254 and MySQL quota 48478491223 passed; other exact-head workflows pending at check |
| Windows runtime | 902384b4b3866ff024c07e03bb92c38f4c12dad2 | Runtime baseline; see verified successor workflow below. |
| Windows compile-only workflow | 4ac8f85db595c625c50259058b7114b5fd717585 | CI 48475637453 and three-installer unsigned rehearsal 48475637433 passed; no runtime code changes from the pinned Windows runtime |
| Native mobile compile-only branch | d3a7e30cb7476f212f3e0701b03d9166b9634cc3 | Historical isolated rehearsal; superseded by unified compilation rehearsal. See GitHub Actions for exact-head evidence. |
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

## Web compatibility review checkpoint

At `4815f93e9d91b473c9c4a92c81a911e8d1a66136`, CI 48496592480 and UAT 48496592464 reported 622 passed, 2 skipped, 4644 assertions; both workflows failed the PHP formatting gate (four files). Cross-platform contract, desktop fixture and MySQL quota workflows passed. Correct formatting and rerun before declaring the candidate green.

Assigned users have explicitly scoped routes for POS, held invoices, sales returns, inventory reads/import/export, transfers, closing, customer and supplier settlements, safe operations, expense workspace and branch reports. The financial report distinguishes current stock/receivables from period ledger totals and excludes unallocated journals for assigned users. Pharmacy-wide liabilities are not inferred from incomplete branch attribution. The legacy global accounting/report exports and administrative routes remain blocked. In addition, assigned-user purchasing (orders, receiving, invoice creation, correction/return), inventory adjustment and batch-status writes, alerts, shared master data changes and the standalone returns history page are not yet fully reconciled. Do not equate the allowlist with complete compatibility; verify required workflows or obtain an explicit release scope decision before deployment.

## Final stabilization checkpoint

At `315c4df15c472a21ce3aa66c476349bebafb29cb`, UAT 48504536758 recorded 621 passed, 1 failed, 2 skipped (4637 assertions). The failing purchase order view contained adjacent Blade directives. The stabilization commit separates the directives, adds a compile-and-PHP-lint gate for all Blade views, and expands purchase form regression coverage. Await exact-head CI before closing this gate. No production change is authorized.

Branch purchasing and stock mutation routes, scoped return/credit endpoints, live operational alerts and return history have now been implemented on the candidate, not yet fully verified. Historical unscoped notifications and shared master-data administration remain restricted. Do not grant legacy unallocated purchase access automatically. A final parity review and explicit acceptance of remaining restrictions are required. Practical testing and release signing are independent gates.
