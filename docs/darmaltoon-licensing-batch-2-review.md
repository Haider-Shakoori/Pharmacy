# Batch 2 Platform review checklist

The draft is stacked on Batch 1. It does not turn on edition enforcement or replace the existing plan/billing and subscription edit screens. Keep the entitlement admin feature disabled in any existing environment that has not approved the schema and access setup.

Use a disposable test environment with synthetic records and dedicated platform administrators. The plan scope edits templates; the customer scope stages full snapshots. Grant each capability separately and verify that an administrator with one scope does not get the other. Test active/deactivated admin, explicit confirmation, same-plan customer isolation, stale revision rejection, downgrade rejection, and rollback when an audit write fails. For plan/template and customer forms, check English, Dari and Pashto, including paid subscriptions that formerly had a trial.

```sh
php artisan test --filter='Entitlement(AdminAccess|ConfigurationService)Test'
```

Before enabling on a new environment, verify the additive central migrations on that engine and configure least-privilege administrator allowlists for both scopes. Existing contracts, price, subscription dates, activation status, and runtime access must not change when staging a template or snapshot. Production enablement, schema changes, upgrades and downgrades require separately reviewed rollout steps.
