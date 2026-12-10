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

## Verified automated baseline and release handoff

The exact candidate `ab63e2df85536a6bd1120f185ea1380788d3dcfa` passed CI 48504988427, UAT 48504988711, integrated contracts 48504988470, desktop fixtures 48504991405, and MySQL quota 48504988333. CI recorded 622 passed, 2 skipped, 4667 assertions; apex-domain routing additionally passed 4 tests/11 assertions. All compiled Blade views, Pint, Composer audit (no advisories reported) and frontend build passed. A comparison from `a1c7cafd14f1310db9d0958761ebe82ff31b9e73` showed 17 descendant commits and no mobile source or mobile packaging workflow changes. At that earlier exact revision all nine workflows passed, including Android/iOS compile-only run 48479524191. Native packages are still synthetic-key compilation rehearsals, not signed deliverables. Do not mislabel previous build evidence as a run at the latest backend SHA.

### Outstanding release blockers (not optional)

- The previous deployed web revision supports live branch assignments via its own flag. The candidate web controller only persists drafts; migration retains legacy restrictions. The service named BranchAssignmentService::saveDraft actually writes live access and is not the web draft controller. Audit all callers and reconcile live assignment publication, audit trail, legacy flag compatibility, revision invalidation, and native grant revocation before offering activation. Do not enable the live assignment path or the default-off native feature flags simply because CI passed. Separate multi-branch desktop work must be reconciled with its owner, not overwritten.
- Confirm the two skipped test cases and their applicability. Automated tests and compile rehearsals do not demonstrate real iPhone checkout stability, Windows installer/SQLite upgrade, LAN authorization, or production migration compatibility.
- Explicitly accept or reconcile remaining legacy unallocated purchase access, historical notifications, shared master-data administration, and pharmacy-wide reports for restricted users.

### Practical acceptance sequence (disposable data only)

1. Record exact backend/mobile/desktop revisions and test package digests. Use a disposable tenant and local database, approved test signing identities, and synthetic customer/medicine records. Never use production keys in compile rehearsals.
2. Exercise each entitled operating mode, seven-day trial, paid expiry/renewal, wrong tenant/device, quota exhaustion, license-first enrollment and logout/restart. Verify standalone never sends pharmacy data to sync endpoints.
3. On iPhone and Android, perform cash and credit checkout, rapid repeated taps, receipt/share failure, app restart and interrupted network. Verify one intended sale, matching stock and payment totals, no crash, and recoverable pending operations.
4. On Windows, verify standalone, main server and LAN client install/upgrade, branch enforcement on server and terminal, offline sale, reconnection, replay and branch reassignment. Keep connected-online package acceptance separate.
5. Rehearse branch permission migration on a populated disposable copy, preserve old assignments and test permission reduction, branch switching, rejected/pending transactions, same-location returns and supplier credits, financial totals and notification confidentiality. Check web/native behavior together before live assignment publication.
6. Verify encrypted backup restoration, retained identity, inventory/accounting reconciliation, and upgrade without uninstalling or clearing application data. Record pass/fail evidence and stop on data loss, leakage, incorrect balances, or crash.
7. Only after all applicable gates pass, obtain release approval, independently verify signing pins and final package signatures/digests, and obtain separate deployment approval with migration/backup/rollback plan.

No production authorization has been granted. The release acceptance checklist remains open for installed-device and rollout gates.

## Gated branch assignment publication implementation

The candidate now separates true draft persistence from explicit publication, adds reviewed-draft digest checking, transactionally records before/after audit evidence and retains the old boolean restriction column where present. Publication is default-off. The new tenant audit migration must be rehearsed on a disposable populated database. Live rollout still requires native grant/revision propagation, offline revocation limits, positive end-to-end acceptance and separate approval. This is not evidence that issued offline grants are instantly revoked or that the complete deployed user-administration experience has been restored.

## Scope publication revocation hardening

The shared server-side branch scope digest now includes the most recent audited publication ID for that user. A scope issued before an assignment change cannot regain validity merely because a subsequent publication restores the same assignment. Users without publication history retain their existing revision algorithm. Web and authenticated mobile/desktop scope paths use the same calculator, and branch sync rejects mismatched revisions. The regression fixture exercises draft-only behavior, publication, restoring the original access and rejecting the original revision. Offline signed grants already issued cannot be invalidated on disconnected devices by a server-only change: the inspected legacy desktop branch grant is capped at 900 seconds (and may expire sooner); native device behavior and mobile grant lifecycle still require acceptance. The default-off publication and offline rollout flags remain unchanged. This hardening does not automatically cover role/permission changes made and reversed outside the audited publication path.

## Native offline recovery regression

Publication implementation `657a7ba1d69f551c51671d2ea37fc7724cae3acf` passed all five triggered workflows. The mobile grant verifier caps authorization at 15 minutes and checks signature, device/account/session binding, expiry and the persisted clock/issuance floor. The existing mobile tests cover restart, invalidation, rollback and branch-specific database isolation. The added test installs a narrower fresh grant, rejects the removed branch and replay of the older signed grant, requires a new revision-scoped database namespace and checks that a representative retained pending-sale record survives both replacement and invalidation. This is a secure-store fixture, not an actual offline sale replay or installed-device acceptance test. Windows compile-only evidence remains at `4ac8f85db595c625c50259058b7114b5fd717585` (both workflows passed); no Windows code changed. Do not enable offline grants or publication yet. Native test and compilation workflows must pass for this new test revision.
