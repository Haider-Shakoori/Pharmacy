# Standalone dashboard display name

New standalone setup asks for an optional local pharmacy display name in English, Dari and Pashto. Setup holds it as a local preference until activation is verified. During first database initialization the display profile and database identity are created together in SQLite. Existing identities and profiles are never overwritten, including when setup is rerun. Lookup requires the current licensed tenant ID and matching SQLite database instance; copied or corrupt metadata cannot replace the registered name.

The display name changes the standalone dashboard label only. It is not the registered pharmacy name, is not synced, and does not affect POS, receipts, credentials, licensing or LAN identity. Leaving it blank falls back to the existing registered label. The Windows fixture verifies both creation and restart, rejects a mismatched tenant, and verifies that a second initialization cannot replace even an originally blank profile.
