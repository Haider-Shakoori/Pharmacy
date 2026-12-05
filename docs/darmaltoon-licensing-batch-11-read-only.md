# License Security Center read-only foundation

The dashboard is disabled by default and independently scoped. In a non-production setting with the entitlement audit migration applied, allowlisted active Platform administrators can see aggregate contract and registration counts and a bounded sanitized entitlement audit. The dashboard passes no target IDs, actor IDs, key hashes, key hints, activation tokens, device identifiers, names, or contact records to the view.

The stored contract status counts are not effective-health or risk determinations. Check-in staleness uses the same 24-hour threshold and timestamp fallback as the existing monitoring service. The registration totals exclude revoked licences and revoked device registrations. There are no mutations, security actions, notifications, device details, or event producers in this slice.

## Verification

```sh
php artisan test --filter=LicenseSecurityCenterTest
```

Use both the existing entitlement admin flag and the separate Security Center read flag and allowlist only in a safe fixture environment. Scope changes to an existing environment require their own authorization. No application builds or production changes are required for this draft.
