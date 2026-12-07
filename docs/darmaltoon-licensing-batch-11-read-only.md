# License Security Center read-only foundation

The dashboard is disabled by default and independently scoped. In a non-production setting with the entitlement audit migration applied, allowlisted active Platform administrators can see aggregate contract and registration counts and a bounded sanitized entitlement audit. The dashboard passes no target IDs, actor IDs, key hashes, key hints, activation tokens, device identifiers, names, or contact records to the view.

The stored contract status counts are not effective-health or risk determinations. Check-in staleness uses the same 24-hour threshold and timestamp fallback as the existing monitoring service. The registration totals exclude revoked licences and revoked device registrations. There are no mutations, security actions, notifications, device details, or event producers in this slice.

## Verification

```sh
php artisan test --filter=LicenseSecurityCenterTest
```

Use both the existing entitlement admin flag and the separate Security Center read flag and allowlist only in a safe fixture environment. Scope changes to an existing environment require their own authorization. No application builds or production changes are required for this draft.

## 2026-12-08 verification checkpoint

This file's original description above is the initial read-only slice, not the current full Security Center. At `3bec6c93656404b3b36baf1f40c01eef88c9a581`, subscription-scoped device and allocation summaries, sanitized audit pagination, released quota observations, and separately authorized revocation are implemented. All five `LicenseSecurityCenterTest` cases passed in [Laravel CI](https://github.com/Haider-Shakoori/Pharmacy/actions/runs/47909387254). The wider regression suite reported 526 passed, two failed, and two skipped; the successor fixture stopped before its integrated Security Center assertions. Batch 11 therefore remains open for integrated verification.

Follow-up commits `56376f0` and `b305266` short-circuit optional lease observations for unbound claims and restore the central context after an expected rejected successor publication in the test fixture. These changes are not yet verified by CI at this checkpoint. Keep the tenancy-isolation assertions intact. Re-run the complete Laravel and web UAT suites, including the successor/lease observation assertions, before closing this batch. Flutter formatting and static analysis failures are separate cross-platform release blockers. No merge, rollout, customer data change, or feature flag activation is authorized.
