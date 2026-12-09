# Hosted user and branch quota write paths

Hosted user creation, status changes and role updates route through the tenant quota lock when its schema exists, even if the compatibility flag is off. Owner provisioning uses the same lock without reactivating or replacing existing credentials. Branch creation, status changes and default stock provisioning likewise share the lock. The main branch and branches with stock cannot be deactivated, and existing records are not removed when quota is reduced. A genuine legacy installation with no projection remains uncapped; missing state on a tenant with release evidence is not a legacy grant.

Published successors are enforced only through the exact released transaction scope. Direct non-HTTP hosted writers acquire that scope when successor evidence is present and neither transaction is open, or fail closed if the scope cannot be resolved. A release racing with provisioning cannot turn a held write into a compatibility write.

Current mobile/desktop push use a shared list of supported operational events. Neither accepts user or branch creation or reactivation; desktop may pull centrally managed dependencies. No hosted interactive user/branch import route was found. Future writers must use the guarded service. Whole-database administrative restore is not ordinary import and must retain separately approved migration, tenant reconciliation and release evidence; this change does not authorize or alter restore.

Targeted syntax checks are independent of the Batch 14 integrated regression, authorization and concurrency acceptance.
