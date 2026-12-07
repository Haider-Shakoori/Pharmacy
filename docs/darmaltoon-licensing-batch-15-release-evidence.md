# Darmaltoon Licensing 2.0: release evidence and gates

**Status: development drafts; not a release candidate.** This is a dated check of individual revisions, not approval to merge or deploy. The separate POS feature is deferred; repeat only existing-workflow regression checks required by licensing. No customer contracts, prices, licenses, records, or production state should change as a result of these drafts.

## CI evidence as of 2026-12-05 13:14 UTC

| Draft | Observed head | Verified at this head |
| --- | --- | --- |
| [#127: Edition and entitlement foundation](https://github.com/Haider-Shakoori/Pharmacy/pull/127) | `fe0f9617f1676e6a315f0399f06012b6e08f0f98` | [CI](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/47519950560) and [web UAT](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/47519950579) passed; 221 Laravel tests. |
| [#128: Platform plan and customer editor](https://github.com/Haider-Shakoori/Pharmacy/pull/128) | `740ffb08aab46a4d08cde3ecc92a0d68417b9e5b` | [CI](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/47520672052) and [web UAT](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/47520672070) passed; 234 Laravel tests plus four targeted routing tests. |
| [#129: Hosted user/branch quota foundation](https://github.com/Haider-Shakoori/Pharmacy/pull/129) | `91824588ab0e7c30432ae264ac46860742982c5e` | [CI](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/47523675414) and [web UAT](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/47523675406) passed; 271 Laravel tests, one deliberately skipped MySQL fixture in that suite, and four targeted routing tests. The separate [MySQL fixture](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/47523675436) actually executed: 1 test, 14 assertions. |
| [#130: Publication/signing/runtime contracts](https://github.com/Haider-Shakoori/Pharmacy/pull/130) | `fcc318b9038b66b75066495380d5dbea7a122cc9` | [CI](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/47523803706) was in progress when checked; [web UAT](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/47523803683) passed (412 Laravel tests and a selected web UAT check). Android UAT skipped; iOS/Windows were not verified by these runs. |

All four PRs were draft, open, and unmerged. #129 and #130 diverged from common commit `2990fbc2ee37903680d35955f936e652ac05cc8b` when compared. Reconcile them in one reviewed integration branch, do not treat a vote on one PR as approval on another, and re-run the checks on the final release commit. If any listed head moves, retain these results as historical and replace the release evidence with results for the new head.

## Acceptance matrix for the integrated candidate

| Surface | Required proof before eligibility for production | Status in this snapshot |
| --- | --- | --- |
| Platform | Edition matrix, plan-template isolation, authorized customer overrides, exact UTC interval, purpose-specific audit records, denied unauthorized edits, and rollback preserving issued terms; rehearse English, Dari and Pashto workflows. | Web/fixture tests on #128; cross-surface staging and manual language checks pending. |
| Hosted user/branch limits | Web and desktop-API create/reactivate vs at-limit; active owner and default branch counted; disable/retry works; no old records removed; race and rollback in representative central and tenant MySQL. | Scoped InnoDB last-slot proof on #129. Production-engine/version, multi-tenant topology, and integrated publisher not verified. |
| Device and channel boundaries | Test every edition against web, Windows, Android, iOS, API, LAN, and synchronization; distinct device limits; scope and revocation; existing customer stays at existing rights. | Draft policy/components; complete middleware, trusted evidence providers, activation, and installed-client checks pending. |
| Windows/Desktop | Recover exact December v1.0.13 source and preserve uncommitted work before integration; test fresh installer and upgrade, signed executable/update, LAN pairing/seat limits, shared quota, and DPAPI/TPM/hardware replacement paths as applicable. | Source recovery and Windows runtime unavailable for this snapshot. No installer or release artifact verified. |
| Android and iOS | Run independently on supported runtimes; activate/login, sync, offline expiry, renewal, lease recovery, replacement, and backward compatibility. | No Android/iOS runtime proof in listed jobs. |
| Standalone and network privacy | Fresh setup in 2–5 minutes excluding import, local backup/restore, existing core workflows, LAN behavior; monitor network and confirm no operational data or synchronization requests. | No standalone installer, runtime, or egress proof. |
| Lifecycle and integrity | Authoritative valid/expired/suspended/revoked/tamper states; exact timing; transaction never partially commits; safe read/export; review/reset history; actual signed manifest + platform signature validation using representative packages. | Isolated code/fixture work only; real-client timing, updater, cert signing, and release verification pending. |
| Migration and restore | Audit revision/digest agreement, lock safety, data consent gates, controlled reconciliation; restore disposable central and tenant DB, confirm old clients, compare record counts/checksums, prove no auto-upload. | Pending staging rehearsal; standalone-to-cloud preview is not migration execution. |

**Decision:** no production rollout, enforcement flag change, release signing purchase, or customer migration from this checkpoint. An on-call owner must sign the integrated evidence and the rollback rehearsal before requesting explicit release approval.

## Consolidated release-readiness checkpoint — 2026-12-08

This checkpoint supersedes the earlier snapshot for readiness decisions, without discarding historical evidence. No candidate has been approved for deployment.

| Gate | Latest observed evidence | Decision |
| --- | --- | --- |
| Laravel and web | PR #131, c59057c: [CI](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/47920451588) queued; [UAT](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/47920451388) pending. Previous CI: 542 passed, 2 failed, 2 skipped. | Open; verify the exact final revision. |
| Central/tenant quota and desktop contracts | c59057c: [MySQL](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/47920451506), [desktop contracts](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/47920451477), [HTTPS recovery](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/47920451681) queued. | Open; staging restore and integrated tenancy proof still required. |
| Flutter | c59057c: [mobile CI](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/47920451456), [validation](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/47920451439), [Windows Flutter](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/47920451691) queued. | Open; verify formatter/analyzer/test gates, Android and iOS actual builds and runtime. |
| Native Windows desktop | 43f62df [desktop CI](https://github.com/Haider-Shakoori/PharmaDesktop/actions/runs/47919248136): build succeeded, 160 unit passed / 2 skipped; 96 integration passed / 1 failed / 1 skipped. FEFO replay returned the same movements in different order because movement IDs created in the same millisecond do not imply allocation order. [bb4f977](https://github.com/Haider-Shakoori/PharmaDesktop/commit/bb4f977e70ea47de1e4e51ded3ed0a0cf8020f82) orders replay by batch expiry (null last), then batch ID, matching the existing allocator. This regression fix does not implement the deferred POS feature. | Open; rerun exact new desktop head and Windows runtime tests. |
| Batch 11 | Security Center and scoped lifecycle implementation present; final integrated CI not green. | Open verification. |
| Batch 12 | Review, hosted consent, source snapshot/export, staging and preflight reconciliation implemented. Standalone/mobile consent, target schema mapping, secure transfer, restore/rollback and edition/allocation execution incomplete. | Keep topology and allocation transitions blocked. |
| Batch 13 | Release tooling and explicit Windows verification action implemented. Flutter runtime entry point, secure installer handoff, independent signing credentials and platform signing, key lifecycle and complete artifact checks remain open. | No signed production release. |
| Batch 14 | Regression corrections committed; final exact-revision workflows and device/standalone/LAN/restore checks incomplete. | Not passed. |
| Batch 15 | This acceptance record and the rollout/rollback runbook are prepared. | Preparation only; no approved release candidate. |

**Next decision:** finish the remaining source integration and CI failures before freezing the candidate. Compare the exact repository heads and dependency ancestry, preserve separate Multi-Branch Desktop Batch 7 and deferred POS scope, verify actual production baseline read-only under authorization, and rehearse signed client builds, tenant isolation and restoration in disposable environments. Never claim green verification based on historical runs or queued jobs. No production deployment, migrations, signing-key generation, customer data transfer, release or flag activation occurred in this checkpoint.
