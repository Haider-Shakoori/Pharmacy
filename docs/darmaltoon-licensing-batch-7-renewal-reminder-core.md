# Batch 7 renewal reminder presentation core

This pure policy does not schedule or send notices, change subscription status, enforce access, or write billing records. It consumes a server-authorized trial/annual term, verified contract start/end, and independently trusted current time. If bounds are invalid or current time is unavailable, no reminder or progress is inferred.

Thresholds are inclusive at the exact UTC duration boundary. Annual reminders select the most urgent applicable tier: 30 days (renewal notice), 15 (dashboard), 7 (prominent), 3 (login), 1 (expiry warning). Trials use 3 days, 1 day and the final **6 hours**. Expiry itself emits no near-expiry reminder; separate runtime licensing rules handle expiration. Days are 24 elapsed hours and do not shift with timezone/DST changes. The UI can format times locally.

Progress is elapsed percentage, truncated and clamped to 0–99 before expiry and 100 at or after exact expiry. Remaining seconds round up so an active fraction of a second is not reported as zero. A future start suppresses renewal tiers. Before any real notices, integrate role-aware UI and deduplication preferences separately; no operational restriction follows from any reminder.
