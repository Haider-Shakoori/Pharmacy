# Darmaltoon integrated acceptance checkpoint — 2026-12-08

**Decision: development rehearsal; not an approved release.** No production changes, installer publication, flags or customer migrations are authorized. Preserve separate Codex Batch 7 and deferred POS scope. Practical tests and final builds are deferred until coding is complete.

## Pinned verified source

| Candidate | Exact SHA |
| --- | --- |
| Laravel / Flutter integration | `f39dfce5bb785cbe16455ebf8ae351d9d04a503f` |
| WPF integration | `eb4fa73398dca1440087c69c167b84cca6058257` |
| Flutter last full native-independent CI | `a9616e439e55498c8fee325fdc16e511d2894d9b` (later changes are PHP/workflows; exact final Flutter suite still required at release freeze) |
| Separate backend PR #133 | `90e594ac61204e7ee8658af94deabad731088a7c` |
| Separate desktop PR #81 | `5a0817d3f2a3d30339620e211f6964acd01c41e0` |

## Automated evidence

- [Laravel CI](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/48056609625), [web UAT](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/48056609638), [formatting](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/48056609497), [MySQL](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/48056609636), [desktop contracts](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/48056609653), [fresh synthetic cross-platform signatures](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/48056609585): all successful at the pinned backend head.
- [Flutter validation](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/48052680121), [mobile CI](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/48052680156), [Windows Flutter CI](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/48052680178): 329 tests, zero analyzer diagnostics on the pinned Flutter revision; no installed mobile device proof.
- [WPF CI](https://github.com/Haider-Shakoori/PharmaDesktop/actions/runs/48050674760): Windows 298 unit and 217 integration tests passed; preview compilation and Linux checks passed. No production installer or paired LAN acceptance.
- Released sync regression enforces one event per authorized transaction, preserves the controller rollback boundary and keeps legacy transactions unchanged. Transaction tests do not prove every native device-proof path.

## Remaining engineering gates (before practical tests)

- [ ] Codex Batch 7: operational desktop startup, branch switching/refresh/logout, branch-scoped POS/purchasing/inventory/accounting, normal sync and preserved outbox, operational server/terminal enforcement, admin approval UI, transfers and financial reports. Keep original feature branches untouched until independently reviewed. Incorporate only reviewed final source, rerun all checks.
- [ ] Audit release integrity user-facing entry points and secure installer/update handoff against the current source; the presence of a verification card or download adapter is not proof of runtime enforcement. Review trust pin provisioning, rollback state, key rotation/revocation and fail-closed behavior.
- [ ] Review hosted successor branch quota provisioning and lock ordering, extended mobile stream authorization and actual released-token transaction coverage. Preserve existing fail-closed scopes; do not infer a successful runtime from a mocked auth fixture.
- [ ] Confirm the release scope freeze: no automatic database transfer, topology cutover or edition/allocation transition unsupported by the successor guard. Full operational migration remains a separate follow-up; preserve existing work default-off.

## Final practical acceptance (deferred)

| Surface | Required evidence |
| --- | --- |
| Platform / web | Edition and channel matrix, assigned branch isolation, quota limits and revocation; legacy grandfathering; English/Dari/Pashto RTL; approved synthetic data only. |
| Android / iOS | Fresh license-first activation/login, device proof, offline lease expiry/renewal/replacement, interrupted sync, permission changes, retries and backup/restore; separate supported device evidence. |
| Windows standalone | Fresh install/upgrade, local operations, license expiry/tamper and backup/restore; no operational cloud egress. |
| Windows connected / LAN | Signed branch scope, A-to-B switching, stale replies, scoped sync, queued work preservation, branch revocation/expiry, terminal-specific permissions, seat limit and paired LAN test. |
| Accounting/inventory | Exact balances, sales/returns, purchase receipts and refunds, expenses, transfers, closing, rollback and duplicate prevention. |
| Staging/restore | Disposable central/tenant databases, real MySQL compatibility, backups, restore and reconciliation, old client compatibility; no live customer data. |
| Release integrity | Actual platform signatures, independently provisioned trust pins, exact artifact hashes, rollback/rotation, immutable version records and independently approved publication. |

Final APK/IPA/Windows installer generation is deferred. No signing credentials or secrets in repository. Capture exact source and artifact checksums; verify the same final candidate, then obtain explicit production approval and rollback readiness. Any changed source invalidates its earlier exact-head acceptance. This documentation branch leaves the verified integration source head unchanged.
