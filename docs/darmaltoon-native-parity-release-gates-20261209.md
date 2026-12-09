# Native parity and release integration checkpoint — 2026-12-09

Status: native correction coding landed on parity feature branches; release integration remains open. This checkpoint supplements, not replaces, the existing reconciliation tracker. No production or feature-flag changes.

## Verified source checkpoints

| Source | Exact revision | Evidence |
| --- | --- | --- |
| Pharmacy parity | 6c2cc2e5ce57cf14557521c396ec504e4c2360a2 | Latest CI 48148548122 in progress at checkpoint |
| Desktop parity | b9346efe6c5350be741b33a06ca398ce134bc2de | desktop-ci 48148262814 passed |
| Mobile parity before new correction UI | 2fe089cdf909f79452a0d1858f3b16b143c11d50 | Flutter Mobile CI 48146511229 passed |
| Native backend correction test | ae4dc68c0d4806ae90ecf1a37840e6363e4874ae | 575 Laravel tests passed, 3337 assertions, 2 skipped; formatting subsequently corrected; full CI pending |
| Licensing backend/web | e28a3d6372981bbfa9223f911ae96c1142864ff9 | CI and compile-only mobile rehearsal passed |
| Licensing desktop | faaa80c815e7b9ac44b84497a7be4aded17b0059 | desktop-ci and compile-only Windows rehearsal passed |
| Separate mobile PR #132 | e9aabc5716d1be0b9e81e8e52f65f84d732547e7 | CI, Flutter Mobile CI and UAT failed |
| Separate multi-branch PR #133 | 90e594ac61204e7ee8658af94deabad731088a7c | CI passed |
| Separate desktop PR #81 | 5a0817d3f2a3d30339620e211f6964acd01c41e0 | desktop-ci passed |
| Deployed web branch work (PR #136) | c9462f46cac36aff3c372e6fabb5b21793a85ffd | exact-head CI failed; retain deployed file-level changes and reconcile explicitly |

## Completed on native parity feature branches

- Connected correction draft completion command: original line snapshot, branch/scope/business-date checks, exact authorization, linked replacement provenance, atomic receipt and supplier invoice posting, idempotent retained retry.
- Desktop and mobile draft editors: add, modify and remove medicine lines, quantity/cost/discount/landed cost, optional batch and manufacture date, expiry and sale price, due date, server-confirmed stock and payable. Standalone local workflow preserved.
- Regression fixture exercises correction, rejected stale snapshot, accepted repost and identical replay. The fixture passed at the cited checkpoint.
- Mobile transfer read policy aligned with the server's authorized-endpoint visibility; mutation permissions remain separately enforced.
- Earlier POS, held invoice, CSV, return/refund and session changes remain on parity branches.

## Release gates still open

1. Obtain exact-head full Flutter and Laravel results after the correction editor and formatting changes. Check additional desktop tests and concurrent head changes rather than overwriting them.
2. Fix separate mobile PR #132 failing checks. Reconcile PR #133, #81 and the deployed web hotfix paths without taking over the separate branch work. Validate exact shared API, migrations, signed grant, LAN, stock and accounting behavior.
3. Reconcile the parity branches into the licensing/release integration baseline using the existing three-way review inventory. Recheck the complete source trees at the refreshed heads. No blind merge, no source branch reset and no blanket conflict resolution.
4. Run full integrated automated regression; confirm native correction/CSV capabilities, web-managed branch assignment, signed permission expiry, subscription limits, offline/LAN isolation and reconciliation under feature-off and feature-on test configurations.
5. Practical Windows, Android, iOS and LAN tests and release packaging are intentionally deferred until coding/integration acceptance. No production deployment without separate approval.

Do not activate dormant policy switches, run production migrations, or publish packages based on this checkpoint.

## Follow-up checkpoint — 2026-12-09

- Desktop integrated parity head `058fde50c7488419fee6eed59b06478c6299c51e`: desktop-ci run `48149882696` passed. This is stronger evidence than the source-only parity checkpoint, but is not a practical installed-app/LAN acceptance result.
- Pharmacy native parity `6c2cc2e5ce57cf14557521c396ec504e4c2360a2`: run `48148548122` failed at PHP formatting for `app/Services/Mobile/MobileSyncPushService.php`; do not mark CI green.
- Mobile rehearsal `e4d25c3311a7e9197558baaa97b1bef184a48b0e`: CI, UAT, mobile validation, MySQL and desktop contract fixtures passed. Android and Flutter Windows gates stopped at Dart formatting. Applied exact diagnostic patch (formatter blob `2f5914cafb2fe21275869de59e75b181bd5e6940`) in `26f2d5a604c805f280021f10aecb51854d6166df`; eight new workflow runs started, results pending.
- Separate PR #132 head `e9aabc5716d1be0b9e81e8e52f65f84d732547e7`: PHP formatting and Flutter analysis remain red. Keep these separate from the integrated mobile rehearsal result; do not mark resolved by the rehearsal patch.
- No changes to production, release switches, migrations or package publication. Next: exact formatter remediation of native parity, PR #132 reconciliation and complete shared-source review; retain practical tests and packaging for final acceptance.

## Batch 8–10 quality remediation follow-up

- Applied the exact CI-generated patches for 33 PHP and 34 Dart files to PR #132 in `008b9676598d0947e2afe8a609657c8745213da1`. All 67 final blob hashes matched the diagnostic diff targets; restored the log-redacted authorization interpolation before hash verification. No quality gate, runtime configuration or production changes were made. Full exact-head CI remains required.
- Diagnostic candidate analysis reduced 126 reported Dart issues to three informational `avoid_dynamic_calls` diagnostics; these are not yet independently resolved. Strict CI outcome remains open.
- Native parity PHP formatting failure is separate and remains open. Do not substitute the PR #132 mobile sync file for the native parity version; it contains newer purchase command changes.

## Final strict-quality remediation follow-up — 2026-12-09

- Mobile integration rehearsal `26f2d5a604c805f280021f10aecb51854d6166df` now passed all eight push workflows, including Flutter Windows Offline EXE (`48221328032`). This is branch-level evidence, not unified release acceptance.
- PR #132 `008b9676598d0947e2afe8a609657c8745213da1` narrowed failures to one PHP formatting issue and three Dart informational diagnostics. Applied the exact Pint import patch and typed map reads using patterns already passing on the integration rehearsal in `0c73733793c7c78c362a72fd0c9f507fb95634c4`; six strict workflows in progress. No gate changes. Do not treat candidate corrections as verified until exact-head CI passes.
- Native parity formatting remains isolated from PR #132. Started targeted read-only GitHub Actions Pint preview (`48224466211`) on `ci/native-parity-pint-preview-20261209`, based on exact native source head `6c2cc2e5ce57cf14557521c396ec504e4c2360a2`. Diagnostic-only commit `cebd88e7a2251392872dc958ed70c3cf18f0b407`; original feature branch unchanged. Apply exact patch only after matching source blob and reviewing diff.
- Remaining: native parity formatting verification, PR #132 exact-head verification, source reconciliation and unified regression, then practical acceptance and packaging. No production changes or deploy authorization.

## Native formatting and reconciliation checkpoint

- Native parity Pint preview passed; applied exact one-line correction `dd980452a1921fb98f4add739267ccc85cdde6de`, blob `6d6d71c929b17780d17835793b7577b47023916e`. Full exact-head native CI pending.
- PR #132 `0c73733793c7c78c362a72fd0c9f507fb95634c4`: five of six push workflows passed at check; Flutter Windows still running.
- Refreshed complete three-way trees against green mobile rehearsal `26f2d5a604c805f280021f10aecb51854d6166df`: native parity 37 incoming-only, 111 rehearsal-only, 191 identical, 93 differing shared paths; deployed web 85 incoming-only, 621 rehearsal-only, 25 differing shared paths; PR #132 zero incoming-only, 100 rehearsal-only, 249 identical, 46 differing shared paths. Counts are snapshot-specific and not additive across sources. Rehearsal descends from multi-branch rehearsal `9129c63f12009631e5db6d46bad91415bdedf8e4`.
- Reconciled seven reviewed independent financial helpers and matching tests into mobile rehearsal `91bcc62aa2c006ae826dbac5ac36adc0ff4844a3`. Three PHP blobs match deployed web exactly; Flutter fixed decimal dependency and composer.lock match native parity. No existing paths overwritten, no checkout wiring or feature activation. Exact-head integrated tests pending. Remaining native incoming-only count from this inventory is 30; shared-file review and deployed web reconciliation remain open. Review full trees again before each subsequent import.

## Purchasing and CSV reconciliation checkpoint

- Native parity `dd980452a1921fb98f4add739267ccc85cdde6de` exact-head CI run `48224918950` passed. No further native formatting repair is pending at this head.
- Mobile rehearsal `56d095199f7898a01bb064841eeb8301c22bfee4`: reconciled 16 paths covering PHP purchase settlement and tests, matching web/native medicine and stock import services and six localized dictionaries, Flutter CSV parser/tests, receipt draft validation/tests and server-side receipt capture. Preserved the existing desktop digest-aware inventory adjustment service (its extra optional parameter is compatible with the six-argument CSV caller). Backend capture and mobile draft now both permit absent batch/manufacture metadata while retaining expiry validation. Existing integrated receipt fixture now checks nullable fields, idempotency and no inventory posting.
- This is source reconciliation only; exact-head CI and end-to-end CSV/receipt acceptance are pending. No routes or native CSV activation, new migration, file picker dependency, web hotfix controllers or UI wiring added in this commit. Those still require reconciliation with signed authorization and deployed web behavior. No production changes.

## Native CSV and purchase preview reconciliation

- Exact-head mobile rehearsal `56d095199f7898a01bb064841eeb8301c22bfee4`: all nine push workflows passed, including Windows and integrated cross-platform contract rehearsal.
- Reconciled 13 paths in `95f0574f1c2dae84ab1a64347a7f045d6163fe8c`: native CSV service/controller and tenant import receipt migration, purchase return/reversal and native correction foundations, read-only purchase preview, feature-gated routes, default-off regression, Flutter file selection adapter and pinned dependency. Native return service retains web posting semantics with preview and request-hash checks; desktop CSV also requires the desktop branch grant gate. Existing signed desktop import approval routes preserved. All five new switches default false. No production migration or feature activation.
- Exact-head CI pending, including dependency resolution and lockfile review for `file_picker`. Native purchase mutation dispatch, correction completion, capability advertising, mobile sync transport and client UI wiring remain open. The verified native parity service at the pinned head implements reversal/linked draft but not correction completion; recover the completion implementation from the appropriate source before advertising that capability. Native CSV enabled-path authorization, concurrent replay and size-limit tests still required. Do not infer full acceptance from default-off route tests.

## Purchase dispatch and file-picker remediation

- Reconciled purchase return and linked correction-draft event dispatch in `993d9711e3c317932480fed6d5ca2db4a2dc9d86`. Existing desktop adjustment approval and released mobile outer transaction ownership preserved. Explicit branch scope, channel policy, feature flags and persisted references enforced; correction completion intentionally retained as unsupported until its implementation is recovered. Added legacy/no-authority denial regressions. No new capability advertisement.
- Previous `95f0574f1c2dae84ab1a64347a7f045d6163fe8c` Laravel CI and UAT passed; Flutter Mobile CI and Validation failed at one deprecated no-op file_picker save parameter. Removed only that parameter in `597fc3478ff146bfa6a3fc05db3c76e58646c552`; exact-head automated verification pending. No lint suppression.
- Still open: correction completion implementation and replay fixtures; native capabilities, transport, UI and enabled-path tests; web hotfix reconciliation and unified regression. No production changes.

## Correction completion and transport reconciliation

- Recovered native completion implementation from `MobileBranchCommandService.php` (not NativePurchaseCorrectionService). Integrated in `db50cc5bfe06959ca19f073e44230e20a36ed205`: atomic linked draft edit, original snapshot and authority checks, receipt/invoice posting and command-journal replay. Extended controlled released-controller fixture to cover reversal, stale snapshot rejection, corrected repost and identical replay. Exact-head fixture results pending; not practical device proof evidence.
- Integrated mobile registration flags, branch command permission policy, CSV and purchase preview/command transport, and capability responses in `236d361fbf879b96e8009a9880f3dbc85f5f0e4e`. Retained migration consent, released standalone enrollment guard, standalone network denial and typed report access. Capabilities require current branch authority plus enabled switches; all new flags remain false by default. UI and enabled-path CSV tests remain open. No production changes.

## Mobile purchasing and CSV interface reconciliation

- Reconciled native branch transactions screen and durable command journal in `24748d5426714c373649e01c5371340e0180fb25`: linked correction draft editor, return preview/confirmation, CSV template selection/save and retained import requests. Original scope revision and request identity retained; authority changes clear cached view; existing secure storage and retry semantics preserved. No direct unjournaled purchase command helper imported.
- Prior head `236d361fbf879b96e8009a9880f3dbc85f5f0e4e` strict CI encountered Dart declaration formatting and PHP import ordering; CI diagnostic formatter yielded blobs `e45284bdb6c49c922e94f67bf15cbc75f59e7738` and `ca23715a19c4166f6ec2f76f9fd4a49cd89ec3b7` (both matched in new tree). Diagnostic analyzer reported no issues before new UI changes. New UI/journal exact-head CI pending. Mobile POS and standalone CSV screen parity, backend/web reconciliation and enabled-path acceptance still open. Production untouched.

## POS and standalone reconciliation

- Integrated nine paths in `eaa27c2f0c4337e865c44c3e63822b61e8269887`: mobile POS grid/cart, incremental catalog browsing using existing offset-aware repository, offline walk-in adjustment checkout and models, standalone CSV/receipt correction/return workflows and matching tests. Preserved existing database scope, encrypted backup and standalone network isolation. Hosted walk-in checkout explicitly disabled pending server reconciliation; POS browse settings still need server wiring. Corrected all four reported branch screen analyzer diagnostics from `24748d5426714c373649e01c5371340e0180fb25`. New exact-head formatting, analysis, regression and builds remain pending.
- Remaining: hosted POS server settings and adjusted-sale validation/dispatch, deployed web and desktop reconciliation, enabled-path CSV and correction acceptance, integrated automated verification and deferred practical tests/packages. No production deployment, feature activation or migration.

## Hosted native POS contract reconciliation

- Previous `eaa27c2f0c4337e865c44c3e63822b61e8269887`: Laravel CI, UAT, desktop contract, quota fixture and diagnostic jobs passed; strict Flutter mobile, validation and Windows failed on Dart format/lint. Applied exact diagnostic patches with blob prefixes `5a8f306`, `17b7e41`, `72b43af` verified before ref update.
- `819aa5d37d1068ba6d961565eb457686c68f4fe5`: integrated hosted medicine-grid settings in legacy and released session responses, default-off native adjustment switch/policy, versioned adjusted-sale sync event, authoritative allocation, replay fingerprint and existing branch-sale dispatch. Hosted client submission still deliberately disabled pending cross-channel acceptance and deployed-web checkout reconciliation. Native `PosSaleService` includes native audit/validation and existing rehearsal behavior; do not deploy as a replacement for deployed web checkout, which has additional prescription review, branch access, offline business-date and shift rules, and online walk-in override.
- `1ef10c923a956ba6a7538953a54447a53eb81694`: added native adjusted-sale test for contract mismatch, default-off and policy rejection, success, same-key replay and changed payload denial. Exact-head automated verification pending. Next reconcile shared web checkout preserving those deployed protections and then complete remaining desktop and integrated regression gates. No production deployment, migration or switches enabled.

## Shared web checkout reconciliation

- Previous backend exact head `1ef10c923a956ba6a7538953a54447a53eb81694`: all six triggered workflows passed (including CI, UAT, and integrated contract rehearsal); this does not establish strict mobile build completion.
- `2d8a148ba536b7a575f09b371d57c3032f935bec`: reconciled direct web checkout prescription review and schema/EN-FA-PS resources, online walk-in total allocation and audit, authenticated legacy offline date validation and unconditional finalized-day check for supplied historical dates. Existing branch policy, web branch selection, native replay fingerprint, row locks, cumulative credit and branch credit restrictions retained. Legacy branch_access_restricted helper not imported. Scoped sync historical date rules still require review.
- `695eeb22daaad2cd2b84dfaac4deab01b2244a0f`: direct web RX checkout/replay regression adapted from deployed source; held invoice test remains open, not represented as covered. Exact-head CI pending.
- Pinned deployed PosSaleService references shiftsEnabled(), absent in both pinned DailyClosingService versions; do not introduce undefined method or guess tenant shift policy. Reconcile authoritative shift policy, held invoice endpoints and web grid/views/settings with current branch context before full web acceptance. Desktop integration and unified strict mobile/desktop regressions remain pending. No production changes.

## Held invoices and web POS grid reconciliation

- `673998aa61a0af60a2dac655abec96a4ec094fca`: integrated 19 paths for held invoice persistence/routes, grid and classic web POS views, paginated search, localized UI and settings, and held replay fixture. Adapted deployed handlers to current WebBranchContext, preserve assigned-user credit restriction and settings edition transition link. Existing restricted-user middleware still blocks held endpoints until authorization regression; assigned users' held UI controls require reconciliation. New schema migrations are source only, not applied to production.
- Prior head `695eeb22daaad2cd2b84dfaac4deab01b2244a0f` CI and UAT failed on one obsolete cashier-only RX test (607 passed, 2 skipped, 1 failed in Laravel CI); four other triggered workflows passed. Updated that legacy regression to require pharmacist and complete review; sorted route imports in `0e7314622862ee5168d6655281f6e469a475c0f8`. New head CI pending.
- Shift policy remains unresolved: pinned deployed controllers call shiftsEnabled(), but neither compared service nor persisted settings exposes it. No invented default or cashier shift enforcement added. Next verify current branch authorization, held/grid regression, shift policy source, and remaining desktop reconciliation. Do not deploy or activate features.

## Desktop grid paging and previous web regression verification

- Exact Pharmacy `0e7314622862ee5168d6655281f6e469a475c0f8`: all six triggered workflows passed, including CI, release UAT, cross-platform contract rehearsal, quota and desktop fixture and formatting diagnostics. Strict mobile/Windows workflows were not triggered by this PHP-only change; still require unified exact-head acceptance.
- Desktop integrated parity `058fde50c7488419fee6eed59b06478c6299c51e`: desktop CI 48149882696 passed. Earlier desktop rehearsal `c6faca3ef2ed19aec1a8950af71dd05d8c9013be` is its ancestor (76 commits behind), so no duplicate merge. Its bounded catalog service, pricing and standalone workflows are already integrated.
- Desktop `ca2ad97934620d820f587248fe788b8f694e8056`: added localized 30-card grid page navigation using existing branch-authorized offset search; requests fetch one extra row, reset paging on query/location/settings changes, preserve generation and barcode checks. Exact-head desktop CI pending. Practical WPF interaction verification deferred.
- Shift policy: searched commit history for shift and closing implementation; found original shift features but no confirmed authoritative configurable shiftsEnabled policy. Do not invent a production default; retain existing cash controls, resolve the deployed configuration from a read-only source before merging shift policy. Assigned held endpoints remain fail-closed pending branch tests. No production changes.

## Assigned held invoices and desktop sync contract

- Desktop `ca2ad97934620d820f587248fe788b8f694e8056`: exact-head desktop-ci 48231696699 passed. Inspected PosService outbox and CloudSyncClient transport: existing sale.completed outbox records carrying walk_in_adjustment_v1 are mapped to sale.walk_in_adjusted.v1 at transport; integrated Laravel gateway accepts this event via branch sale authorization. No redundant event rewrite. Hosted feature enablement and actual end-to-end sync still pending.
- Pharmacy `30f10ade5252b36eec1db2d2e434b577f723279e`: allowed audited assigned-user held routes on rehearsal branch, bound held edits/replays to persisted stock location and completed cashier sale, and extended WebBranchWorkspaceTest for denied cross-branch draft/checkout, redacted purchase cost, exact replay, reassignment revocation and unchanged unauthorized stock. Exact-head tests pending; no production rollout.
- Shift policy remains unresolved; unified strict platform regression and release gates remain open. No production changes.

## Scoped adjusted-sale acceptance and historical-date reconciliation

- Pharmacy `30f10ade5252b36eec1db2d2e434b577f723279e`: all six exact-head triggered workflows passed, including branch held-invoice revocation and replay regression.
- `bbfc7518a099de36ded5805d15e62c382cd50abc`: separate authenticated sync from inactive-reference allowance to preserve original business date for scoped sales; historical finalized-day checks now apply to both authenticated paths when date supplied; reject adjusted-sale replay with changed business date. New scoped API regression checks future-date rejection, historical date preservation and exact replay. This tests scoped legacy bearer, not full released-device proof. CI pending.
- Released mobile capability and desktop capability enablement deliberately remain off pending actual device-proof and cross-channel acceptance. Shift configuration still unresolved; no assumed policy. Next complete capability reconciliation and strict cross-platform regression on pinned heads. Production untouched.

## Released branch POS transport reconciliation

- `e0704c1978d7d36d9582e46f87f8d17db2b480fa`: fixed released branch POS transport mismatch (server requires exactly one event per authorized transaction; client previously sent a multi-event batch). Send independent proof-authorized requests, preserve original keys and journal retries, validate each acknowledgement, and add wire regression. Explicitly reject adjusted total in signed branch checkout rather than silently discarding it. Hosted capability remains disabled; adjusted sale local creation in signed workspace and permission/capability proof acceptance still need implementation. Exact-head strict mobile and Windows workflows triggered by mobile changes; do not treat as passed until verified.
- Previous scoped sale date head `bbfc7518a099de36ded5805d15e62c382cd50abc` workflow snapshot: [{"name":"Licensing Desktop Contract Fixtures","status":"completed","conclusion":"success"},{"name":"Licensing MySQL Quota Fixture","status":"completed","conclusion":"success"},{"name":"Release Candidate UAT","status":"completed","conclusion":"failure"},{"name":"Batch 8 Formatting Diagnostics","status":"completed","conclusion":"success"},{"name":"CI","status":"completed","conclusion":"failure"},{"name":"Integrated cross-platform contract rehearsal","status":"completed","conclusion":"success"}]. No production changes.

## Released mobile adjustment capability and formatter remediation

- Prior `bbfc7518a099de36ded5805d15e62c382cd50abc` Laravel CI logs: 610 passed, 2 skipped, 3904 assertions; additional 4 tests passed. Failure was Pint import formatting, not failed Laravel tests. Applied exact diagnostic blob prefix 3c416cc and verified in tree.
- `7f3c71ee2096b388921f4ffb8ce516ede5cb262f`: released capability issued only with existing signed branch authority, mobile operations switch, default-off adjustment flag and required permissions; client uses separate canStageBranchWalkInAdjustment predicate, current grant/registration rechecks, propagates requested total, and verifies capability before commit and transport. Legacy mobile adjustment stays disabled. Signed branch UI and device-proof acceptance remain pending; desktop capability wiring and shift configuration unresolved. No flags enabled.
- `2499a350bd79ea0e1f4e8367ef79c4dbf2f41a26`: applied exact earlier Dart format hunks, verified model and test blob prefixes fdded63/d55eeb8, merged transport hunk without replacing capability gate. Latest exact-head CI pending. No production changes.

## Signed mobile cash adjustment interface and desktop capability

- Exact Pharmacy `2499a350bd79ea0e1f4e8367ef79c4dbf2f41a26`: all eight triggered workflows passed, including strict Flutter mobile validation, Mobile CI and Windows build, Laravel CI/UAT and quota/desktop fixtures.
- `bc74278925b0eea0a34c03b0d6a06998746d807b`: signed branch POS optional adjusted cash total input with EN/FA/PS, rejects insufficient/unauthorized amounts, preserves explicit cash amount and resets on cart/scope change. Legacy desktop signed RBAC access claim now carries native adjustment only if global rollout switch, tenant policy and current permissions agree; existing desktop verifier reads only signed claim. Added disabled/enabled/disabled session regression. This is legacy signed desktop session compatibility, not released Windows device-proof integration.
- `da55bc32609ffe91b77fcfcc77feab1c99a29041`: mobile capability predicate regression for missing authority, disabled policies, permission loss and expired leases/access. Predicate tests are not cryptographic proof tests. Latest exact-head CI pending; formatter may require follow-up. No production feature flag activation or deployment. Remaining: enabled-path signed branch device-proof acceptance, released Windows capability wiring if required, cashier shift configuration, unified integration/release verification and deferred practical tests.

## Released-device acceptance fixture

- Exact `da55bc32609ffe91b77fcfcc77feab1c99a29041`: 6/8 workflows passed (Laravel CI/UAT, Flutter validation, both fixture suites and formatting diagnostics); strict Android and Flutter Windows failed Dart formatter only. Applied verified formatter patches with blob prefixes 6f1497c and dba193e.
- Pharmacy `773834b071bd5b26190dba17d202214086a105b9`: extended real released mobile enrollment/refresh test with disposable stock, signed branch grant verification, enabled/disabled native adjustment, exact cash posting, unchanged replay, changed replay denial and stock decrement assertions. This exercises real challenge-signed activation/refresh and authenticated released API, not physical device or per-request proof testing. Exact-head workflows pending. No production changes.
- Outstanding: released Windows connected session currently uses a distinct token purpose and legacy sync rejects it by design; retain that boundary, reconcile released Windows capability only with authorized protocol. Cashier shift policy source unresolved. Final unified regression and practical device/LAN/package gates remain open.

## Released Windows boundary and exact desktop rehearsal pin

- `773834b071bd5b26190dba17d202214086a105b9` Laravel functional suite: 611 passed, 2 skipped, 3930 assertions; 4 additional tests passed. CI failure was import-order Pint only; real released mobile enrollment, refresh, signed branch grant and adjusted sale acceptance/replay fixture passed. Workflow snapshot: [{"name":"Flutter Windows Offline EXE","status":"in_progress","conclusion":null},{"name":"Licensing Desktop Contract Fixtures","status":"completed","conclusion":"success"},{"name":"Licensing MySQL Quota Fixture","status":"completed","conclusion":"success"},{"name":"CI","status":"completed","conclusion":"failure"},{"name":"Batch 8 Formatting Diagnostics","status":"completed","conclusion":"success"},{"name":"Flutter Mobile Validation","status":"completed","conclusion":"success"},{"name":"Integrated cross-platform contract rehearsal","status":"completed","conclusion":"success"},{"name":"Flutter Mobile CI","status":"completed","conclusion":"success"},{"name":"Release Candidate UAT","status":"completed","conclusion":"failure"}].
- `1e2374b56c621dea8889194521b52d37b9630516`: fixed import ordering and extended connected-Windows signed-session fixture to deny legacy scope, pull and adjusted sale push; assert no sale created. Updated cross-platform rehearsal from obsolete desktop pin eb4fa73 to exact integrated desktop ca2ad97934620d820f587248fe788b8f694e8056 (desktop-ci 48231696699 passed), and added PosSalesTests to integrated Windows verification. Current exact-head CI pending.
- Released Windows operational capability remains deliberately unavailable: connected_windows_session proves enrollment/login but is not accepted as desktop_access, and no released Windows operational sync route exists at this head. Require dedicated current entitlement/session/device and branch-authority validation, not token purpose substitution. Cashier shift configuration remains unresolved; unified release integration and practical testing remain pending. No production changes.

## Connected Windows session identity prerequisite

- Persist and rotate the current connected Windows user/session on proof-bound login; add an internal current-policy/device/session/user validation callback under authority locks. Existing legacy and released network routes remain unchanged; callback is not itself branch or operation authorization. Extend the disposable fixture to cover superseded sessions and inactive users. Exact-head CI is required; no production change, no operational sync enabled. Next: verify CI, integrate explicit branch-scoped operation/payload checks and dedicated v2 routes, then wire the reconciled Windows client.

## Isolated connected Windows branch-sync candidate

- Combine exact session identity commit e023ab30101c408cd15eb6f3a7438fb5b1631df5 with multi-branch backend rehearsal 9129c63f12009631e5db6d46bad91415bdedf8e4. Blob comparison against common base found no overlaps. Separate feat branch for CI; not a unified mobile/web/desktop release. Dedicated v2 status, branch scope, pull and push routes default disabled. Mandatory revision, permission and location gateway checks, per-event released authority transaction and rollback on rejection; no offline branch grant is issued here. Legacy token separation retained. Fix missing strictBranchScope argument in existing released event helper and avoid tenant reinitialization inside pull locks. Added fixture checks for gate, missing/stale scope, denied stream and unsupported event. Exact CI, positive sale and adjustment acceptance, device proof for operations, mobile reconciliation and desktop client integration remain open.

- First connected Windows branch CI (48254661373): 571 passed, 1 failed, 2 skipped, 3422 assertions. Failure at persisted session equality (StandaloneDeviceActivationService line 443); change UTC CarbonImmutable construction to application-zone timestamp storage consistent with released mobile and Eloquent casts. Added explicit persisted epoch assertions. Desktop transport component committed at 3b227617d65236b6e1872e6e16d39a0a9b631e1a, WPF composition still open. Re-run exact head CI; do not enable routes or publish.

- Backend 22362754947893f378b0486876e77505fde508d6 CI 48255321670: 572 Laravel tests passed, 2 skipped, 3451 assertions; four routing tests passed. Only Pint failed (two fully-qualified class references in branch reconciliation). Replace with imports; exact new head verification required. Desktop b909e8793edba1e5e62c71394d504dfba6444716 CI 48255453368 passed. No production change.

## Unified web/mobile and connected Windows candidate

Merge pinned mobile/web rehearsal 1e2374b56c621dea8889194521b52d37b9630516 with connected Windows backend 8fbdafb97eff070919f3044f8250b47a3566d9d0. Complete tree comparison against shared branch base identified six overlapping files. Retain the newer mobile/web middleware, provisioner, pull and push services (already include the relevant formatting/tenant/argument fixes); merge v2 routes and session fixtures additively. Adapt gateway to reuse the outer released Windows transaction without conflating its authority with released mobile. Connected v2 writes are limited to basic branch-scoped sales; adjusted-sale, purchasing and inventory adjustment require separate accepted contracts and remain deferred. No flags enabled. Windows pin 6daa282eec8685fb99735de375717ac488eb0bb7. Exact-head integrated CI, positive operational sale proof and physical tests remain necessary. Cashier shift authority remains unresolved; do not assume a production policy. No deployment.

- Unified candidate d6af2bf37b2c2af0afe8e8fd6136dfceb821f384: Laravel CI passed (48256494501); Flutter workflows still running at inspection. Added explicit default-off connected Windows sale-write switch, distinct from read-only synchronization. Expanded disposable fixture to exercise live permission changes, stale revisions, wrong location/cashier, accepted sale, duplicate replay, exact stock decrement and subsequent permission removal. These are new test assertions pending exact-head CI, not claimed passed. Device-proof binding per operation, production WPF composition and extended transactions remain gated. No production changes.

## Device proof for connected Windows sale submissions

Server-side v2 push challenge reuses persisted one-time device proof under the current released session authority. Digest binds the session token hash, exact serialized HTTP request-body SHA-256 and branch revision. Proof is mandatory for enabled basic sale writes; a single event per proven request preserves transaction boundaries. Existing default-off gates remain. Acceptance consumes proof atomically with the operation; rejected transactions may roll back challenge consumption, but cannot authorize a different body or session. Fixture adds missing-proof, altered-body, consumed-proof denial and fresh-proof idempotent replay. Desktop signing transport must be wired before write enablement; read operations retain existing session authorization. Exact-head CI pending. No production changes.

Released Windows purchasing and inventory write gates: shared exact-event allowlist, separate default-off purchase and adjustment switches, one-time proof for any enabled write, existing current branch/permission/reference checks and signed adjustment receipt retained. Online purchase authorization no longer depends on issuing a legacy offline grant; native purchase contract gates remain required. Regression fixture adds disabled/unsigned denial, wrong batch, accepted adjustment with signed receipt, idempotent replay, changed payload rejection, exact stock decrement and missing purchase reference denial. Positive purchasing acceptance, Windows client receipt/command integration and exact-head CI still open. No production enablement.

- Added positive connected Windows purchase-return acceptance fixture: posted receipt, actual inventory provenance and supplier invoice journal, signed stale-value denial, accepted return, exact replay, changed-payload rejection, stock and payable decrement checks. Fixture uses disposable database only. Exact-head CI required. Positive correction/complete-correction and client receipt fixtures remain separate. No production enablement.

- Fixed purchase return fixture after CI 48267246256 (610 passed, one fixture failure): receipt capture requires explicit stock_location_id matching its order. Added independent untouched purchase correction and completion fixture with exact receipt provenance, stale amount rejection, original cancellation and stock reversal, replacement draft completion, invoice and stock balance checks and fresh-proof replay. Client signed receipt CI 48267399773 passed. New backend exact-head CI pending. No production changes.

Connected Windows read-only dashboard contract: explicit selected branch, current revision and current session permissions; server-computed stocked/expired batch and completed-today sale counts, omitted (null) for unavailable permissions. No tenant-wide local query or offline grant. Added stale scope, wrong branch and count fixtures. Exact-head CI pending. Production dashboard writes remain gated.

Cashier shift reconciliation: restored tenant JSON cashier_shifts_enabled setting, web switch and DailyClosingService::shiftsEnabled(). Missing key defaults true to preserve existing branch behavior; explicit false disables new shifts and new finalization, not historical closing protections or authorized reconciliation. Disabling requires all existing shifts closed; setting and new shift/finalization checks serialize on the tenant setting row. Omitted setting updates retain current value. No new mandatory shift prerequisite for POS was introduced. Existing web/mobile/server writers call shared daily closing service. Added regression coverage. Actual deployed setting was not inspected; reconcile production policy during release acceptance. Dashboard CI 48274344227 and 48274569751 passed. Exact-head CI pending.

Cashier shift client contract: fixed ordered imports after CI 48275714902 (612 Laravel tests/4078 assertions and 4 routing tests passed; formatting only failed). Both mobile registration protocols expose persisted cashier_shifts_enabled; legacy capability advertisement suppresses new shift operations when disabled, released mobile remains without unsupported native shift capability. Flutter stores nullable policy (older servers preserve existing behavior), blocks new shift/finalization requests when disabled, retains web historical reconciliation. Windows dashboard exposes current switch. No offline sales or local authority changed. Exact-head CI pending.

Read-only connected Windows POS catalog added: selected branch/location and revision validated, current pos.sell permission required, only active non-prescription medicines with positive eligible priced stock, capped at 50, aggregate availability and min/max price, no purchase costs. Regression cases for stale revision and unauthorized location. Checkout UI and actual submission remain gated. Exact-head CI pending.

Exact-total opt-in for connected checkout: authenticated sync validates one cash payment matching confirmed total and rejects adjustment combinations; POS service checks authoritative total in the transaction before settlement and on replay. Price drift rolls back stock/accounting effects. Regression added; existing clients without the field retain prior behavior. Exact-head CI pending.

Unified candidate test coverage restored: release UAT, integrated cross-platform signed vectors, desktop contract fixtures and concurrent MySQL quota/recovery fixtures now trigger on the exact unified branch. Cross-platform Windows code pinned to 49216eeb7bc63cc55a5a200b0427cf3e830c52a9 (pending its CI); refresh pin at final reconciliation. Manual Android UAT packaging remains manual, no deployment or distribution steps enabled. Laravel exact-total guard CI 48297117114 passed. Native Windows POS test compile correction and Windows-specific regression workflow committed separately. Operational purchase/adjustment screens and actual installed host integration still open.

Connected stock workspace API: authorized location-specific inventory batch and supplier invoice lists, permission-filtered independently, bounded results and explicit rollout status. Added server-authoritative read-only purchase-return preview with exact original references and current business date, no ledger/stock write. Regression verifies selected location, stale scope, exact invoice and credit calculation. Exact-head CI pending. Windows transaction forms and protected extended-operation persistence still require completion; existing write switches remain off.

Connected purchase return source selector: read-only exact original receipt-line and batch provenance for an authorized invoice; 250-line bound, validates location/supplier/order/posted receipt and permissions. Added positive and stale revision fixture. No inferred batch matching or manual client references. Exact-head CI pending.
