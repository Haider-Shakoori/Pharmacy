# Standalone topology starter catalog choice

New installations selecting Standalone Pharmacy can opt into the starter medicine catalog. The checkbox is unchecked by default and unrelated server/client network fields are hidden for that selection. Setup saves only the local preference. Database initialization and any catalog import remain after license verification; installation never stores a license key in this setting.

The preference uses a nullable field so existing network profiles without it keep their prior behavior. Declining does not remove existing records, and the catalog can be imported manually later. A Windows rehearsal renders the actual setup window, saves both choices, and runs the actual SQLite initializer and catalog seeder, confirming a blank database versus populated catalog. It exercises no production data or service.

This is a first-run UX milestone, not a licensed Desktop Only edition. The dedicated standalone provisioning wizard, pharmacy profile, local administrator, language flow, and full cloud isolation remain separate development work.
