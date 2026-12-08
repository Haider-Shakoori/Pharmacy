# Mobile v2 — Batch 8: Modules and settings
- Twelve-module directory with permission-gated navigation, branded layout and responsive language controls.
- Device language persists in secure storage; fallback to English for unknown values and session-only operation if storage fails.
- Schema v9 adds cached cashier shift status using the existing cashier_shifts pull contract. Current user only, incomplete state and cache timestamp explicitly displayed. Closing is web-authoritative; no native shift mutation.
- Connection settings retain local, cloud and automatic routing. New cloud settings require Darmaltoon domain; registered cloud origin is read-only. Existing stored profiles and live LAN identity verification require Batch 9 integration review.
- Settings show offline lease expiry, not annual subscription expiry, plus cached thresholds. Device unregister requires confirmation and no pending/rejected outbox events; local data preserved.
- Stock transfers explicitly unavailable without an API contract; separate authorized cash-safe web workflow is not a stock transfer.
- No APK/IPA build or production deployment. Native browser handoff and real-device secure storage require final device verification.
