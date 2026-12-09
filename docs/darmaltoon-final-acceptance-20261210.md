# Darmaltoon Licensing 2.0 — final acceptance matrix

Date: 2026-12-10. Status: candidate verification in progress; not authorization to deploy.

## 1. Freeze exact source candidates

| Component | Commit | Verification evidence |
|---|---|---|
| Laravel, web, Flutter | ebfaecaa1673da09be6a46d7700127956483d943 | CI 48389441892; UAT 48389441827; quota 48389441782; desktop contracts 48389441774 |
| WPF desktop | 846f9f9ced4c69f75dcc6a6af419d30bc6ff420d | desktop-ci 48389414141 |
| Integrated workflow with same desktop pin | 70b83bc4f418ea6a1fd0d1af41a00980aae8a9d4 | integrated 48389430456; Flutter CI 48389430401; validation 48389430433; offline EXE 48389430238 |

The integrated pin precedes a documentation-only checkpoint. Reconfirm that the code and test inputs match before crediting its results. Check actual workflow conclusions and failing job logs; a running, skipped or cancelled required gate is not a pass. Previous green runs do not certify a changed candidate.

Keep source branches frozen while the runs complete. This separate documentation branch is deliberately outside the release code candidates. If a functional correction is needed, record the exact failure, review the smallest patch, refresh affected integration pins and run the relevant CI again. No test gate suppression.

## 2. Automated release gates

- [ ] Laravel application tests and Pint.
- [ ] Release Candidate UAT, including all required dependent jobs.
- [ ] MySQL quota and licensing concurrency fixture.
- [ ] Desktop signed contract fixtures.
- [ ] Flutter formatting, analysis, tests, Android and Windows offline builds as configured.
- [ ] WPF unit/integration tests and connected edition compilation.
- [ ] Pinned backend-to-Windows signed contract rehearsal.
- [ ] Review skipped tests and verify their reason; no required behavior left untested without explicit acceptance.
- [ ] Record exact SHA, run IDs, job outcomes and artifact provenance. Do not confuse a successful test compilation with installed-app acceptance.

## 3. Disposable test environment prerequisites

Use synthetic tenants, test-only signing keys and authorized non-production devices. Do not use the BusinessOS VPS, production cPanel, real pharmacy records, or customer license keys for this exercise. Test backend and client builds must have explicit isolated origins and test trust roots. Never copy private keys or bearer tokens into logs or screenshots. Record initial balances and backups and keep rollout gates off outside the isolated test environment.

Recommended fixtures: two tenants; two branches with separate stock locations; owner with all-branch access; single-branch cashier; multi-branch pharmacist; disabled user; sample cash/credit customers; supplier; active, expired and prescription-required medicines; limited stock; repeatable business date.

## 4. Practical acceptance (not executed)

| ID | Scenario | Expected acceptance |
|---|---|---|
| LIC-01 | Web-only, mobile-only, standalone Windows, all-channel subscriptions | Only licensed channels and features available. Confirm canonical platform edition names against current entitlement schema, not marketing labels alone. |
| LIC-02 | Seven-day trial; renew; expire; revoke device or user | Unauthorized activation/operation denied; writes blocked on expiry; authorized renewal/revalidation restores only entitled access; existing records preserved. |
| LIC-03 | Device/user/branch quotas and concurrent activation | No quota overrun, cross-tenant access or unauthorized extra branch; disabled users rejected. |
| LIC-04 | Missing/wrong key, copied license, altered signature, clock rollback | Fail closed. Verify protected clock state and offline expiry; document profile restore/reinstall limitations. |
| LIC-05 | Released Android/iOS activation then login | License first, sign-in second; enrollment retained; invalid/expired/revoked authority not replaced by legacy fallback. |
| WIN-01 | Connected Windows first launch, sign-in and branch selection | Single branch automatically selected when applicable; multi-branch access only assigned; no local pharmacy DB/LAN fallback. |
| WIN-02 | Completely offline Windows and LAN installation | No cloud sync UI or operational calls; only authorized licensing check; server and terminals obey signed local authority. Offline data remains readable as permitted. |
| WIN-03 | Restore/recover approved backup on intended device | Encrypted/authenticated backup, exact identity and authorized recovery; wrong device/tenant denied. |
| OPS-01 | Cash/credit POS, prescription restrictions, hold/resume | Correct stock and invoice totals, receipts, debt, FEFO and permissions; distinguish connected in-session hold from persistent offline holds. |
| OPS-02 | Purchase capture, receipt, invoice, correction and return | Optional batch/manufacture metadata as specified; linked originals, correct stock/ledger/payables; stale review rejected. |
| OPS-03 | Sale return, supplier/customer settlement, expense and reversal | Original references, debt-first allocation, balanced entries and same-key replay; no duplicated effects. |
| OPS-04 | Stock adjustment, write-off, transfer request/approve/dispatch/partial receipt | Exact authorized endpoints, no overselling or overreceipt; quarantine restricted stock; cross-branch access denied. |
| OPS-05 | Shift open/close, finalize/approve/reopen | Current day/location only, expenses accounted for, premature closing denied, expected state checked. |
| OPS-06 | Medicine/stock CSV import, duplicate and malformed rows | Valid template and import; batch/expiry rules and exact authorization, atomic recovery and no duplicate receipt. Verify capability per edition; do not assume every interface supports every operation. |
| OPS-07 | Financial summary, detailed reports, export and administration | Authorized branch only; current balance versus period basis labeled; exports reauthorize, row bound honored; restricted profile editing only when gate enabled. |
| SYNC-01 | Disconnect during push, reconnect and retry | Durable original journal, exact idempotency, no duplicate sale, branch/user isolation, accepted cursor progress. |
| SYNC-02 | Reference and stock conflicts, dismiss, cashier change | Bounded retries, correct dependency ordering, no terminal/dismissed resurrection or cross-cashier resolution. |
| SYNC-03 | Switch branch or revoke permission during pending operation | Preserve original pending event; stale scope/proof rejected; no posting to newly selected branch. |
| UPD-01 | Signed connected manifest, valid publisher, newer version | Explicit check only; authenticated version; confirm download; verify size/digest/publisher before private manual handoff. |
| UPD-02 | Wrong edition/channel/key/signature, downgrade, same-version replacement | Reject; do not advance accepted version or execute installer. |
| UPD-03 | Offline edition and missing trust pins | Connected update path not available; no automatic startup network request; no unattended installation. |
| PKG-01 | Install/upgrade/uninstall on clean and existing Windows test machines | Edition isolation, safe retained local data, correct shortcuts, version, license-first onboarding; no overwrite of unrelated installation. |
| PKG-02 | Android physical device and iOS TestFlight/test device | Activation, launch, offline recovery, background sync, expiry, EN/FA/PS and RTL checks. Build success alone is insufficient. |

For each ID: record build SHA/version, synthetic fixture identifier, OS/device, steps, actual result, expected result, PASS/FAIL/BLOCKED, sanitized evidence, and issue/commit if fixed. Keep financial before/after snapshots and reconcile stock and journal totals. Test one expected rejection for each applicable positive operation. Repeat interrupted actions with the identical event key and verify one business effect.

## 5. Packaging and publication — separate approval gates

- [ ] Independently approve production license and release verification keys and publisher certificate. Do not generate or substitute production keys to bypass approval.
- [ ] Verify exact version/edition, installer trust, native signing configuration and clean CI provenance. Produce test packages only under explicit test configuration; no production distribution until approved.
- [ ] Verify release manifest bytes, artifact size/hash and edition-specific URL; verify detached signature and publisher. Offline/publication helper is not a live endpoint.
- [ ] Publish immutable artifact before replacing the approved signed discovery envelope atomically, only after separate approval. Signed feed authenticity does not guarantee absolute freshness; document withheld update/replay limitations.
- [ ] Review migration compatibility and rollback, backup and recovery procedures in disposable environment first.
- [ ] Obtain separate explicit deployment and rollout approval before any production migration, feature-flag changes, cPanel/VPS deployment or release upload.

## 6. Go/no-go

GO for practical testing only after required exact-source automated gates are green and test environment inputs are approved. GO for packaging/publication only after practical acceptance evidence and signing approval. GO for production only after explicit deployment authorization and a reviewed rollback plan.

Current decision: NO-GO for production. Practical tests are deferred by the user's instruction until coding and automated verification finish. No production changes made.

## 7. Verified CI checkpoint — 2026-12-10

- Confirmed exact release branch heads unchanged: Pharmacy ebfaecaa1673da09be6a46d7700127956483d943; Desktop 846f9f9ced4c69f75dcc6a6af419d30bc6ff420d.
- GitHub comparison confirms 70b83bc4f418ea6a1fd0d1af41a00980aae8a9d4 to ebfaecaa changes only docs/darmaltoon-native-parity-release-gates-20261209.md (six added lines); integrated code/test inputs unchanged.
- Laravel CI 48389441892 passed: 613 + 4 tests, 4504 + 11 assertions, 2 environment-dependent skips; Pint passed all 749 files.
- Dedicated MySQL fixture 48389441782 passed both jobs: one quota test (24 assertions) and one desktop-recovery test (15 assertions). These address the two MySQL-only skipped cases in application CI.
- Desktop CI 48389414141 passed: Linux build-test 370 unit and 226 integration passed, 3 + 2 Windows-only skips. Windows job passed 373 unit and 229 integration with zero skipped or failed. Do not sum duplicated platform executions as distinct tests.
- Desktop contract fixture 48389441774, integrated contracts 48389430456, Flutter mobile CI 48389430401, Flutter validation 48389430433 all passed.
- Release Candidate UAT 48389441827 and Flutter Windows offline build 48389430238 remain in progress at check. The superseded UAT run 48389430431 was cancelled; not credited as a pass.
- Seven of nine workflow categories verified; no new failure confirmed. Practical testing, release signing, packaging and deployment remain unapproved/unexecuted. Source candidates unchanged.

## 8. Final automated verification — 2026-12-10

All nine tracked workflow categories now have successful conclusions for the frozen candidates (Pharmacy ebfaecaa1673da09be6a46d7700127956483d943; Desktop 846f9f9ced4c69f75dcc6a6af419d30bc6ff420d; integrated code-equivalent pin 70b83bc4f418ea6a1fd0d1af41a00980aae8a9d4).

| Gate | Run | Result |
| --- | --- | --- |
| Laravel CI | 48389441892 | Success |
| Release Candidate UAT | 48389441827 | Success |
| Desktop CI | 48389414141 | Success |
| Flutter Mobile CI | 48389430401 | Success |
| Flutter Mobile Validation | 48389430433 | Success |
| Flutter Windows Offline EXE workflow | 48389430238 | Success |
| Integrated cross-platform contracts | 48389430456 | Success |
| MySQL quota and recovery | 48389441782 | Success |
| Desktop contract fixtures | 48389441774 | Success |

UAT web job passed golden-path fixture (1 test, 15 assertions), full Laravel regression, PHP formatting, dependency audit and frontend production build. Android UAT job was skipped: do not credit it as executed. Flutter mobile and Windows workflow job steps covered formatting, analysis and tests; Windows log reports 349 passed. No installer or APK build/upload step was present in the inspected runs. Despite the workflow's EXE name, package generation is not established by that green conclusion. Physical Android/iOS/Windows/LAN acceptance, actual package builds and signing approval remain open. Earlier MySQL and Windows-specific skips were covered by their dedicated jobs as documented above.

Decision: automated workflow category verification complete. Proceed to isolated practical acceptance only with appropriate test environment and build inputs. Do not represent this as installed-app or production readiness. No new application commit, deployment, publication, or production/VPS/cPanel mutation.

## Mobile application-wide error handling follow-up

The previously green candidate is superseded for mobile release acceptance by checkout/privacy and application-wide recovery changes. Mobile candidate at this checkpoint: `e444dcddbc53c1abcc404955572546f15c37ef7b`. iOS Bluetooth declaration added, default receipt view no longer initializes printer discovery, receipt failures handled independently from committed sales. Framework/async/provider handlers, safe render fallback, localized failure classification, session-only diagnostics and user-visible recovery are integrated across the principal connected and standalone screens, branch workflow, synchronization, database cleanup, scanner and operational alerts. Malformed sync responses preserve HTTP status and released authorization denial. No automatic financial mutation retry, external telemetry or production access added. New widget/classification/privacy regressions are committed. Prior checkout CI found formatting and subscription cleanup lint; cleanup changed, formatting and exact-head strict checks not yet verified. Isolated GitHub Actions diagnostic `3071cf0694eb6991eb08d73520b615729316a04c` captures candidate formatter diff and runs strict analysis, error/POS widgets and iOS privacy fixture. New release CI remains pending. Native OS termination, persistent crash reporting across app restarts, and every individual failure path remain unverified; no claim of complete crash immunity. Repeat physical iPhone checkout, scan/print, deny permissions, printer disconnected, background/resume, interrupted network, local storage failure and no duplicate transaction before packaging. No deployment or TestFlight publication.
