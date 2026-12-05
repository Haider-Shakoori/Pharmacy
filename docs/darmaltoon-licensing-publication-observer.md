# Hosted publication observation

This foundation has schemas and a read-only observer. No runtime paths, activation writers or tenant promotion are supplied. The currently staged entitlement and pending request queue are never read by this observer.

- A future authorized writer may record a central effective confirmation that independently contains the published policy. It must never copy an unapproved draft into that table. Its reviewed digest binds the complete versioned policy and publication subject.
- A tenant shadow record carries exact quota bytes, but cannot corroborate an effective publication. Only a durable effective receipt with the exact confirmation ID, subject, revision, digest and quota bytes, plus an independently matching active quota row, can yield a confirmed observation.
- Compare named connection scopes, re-read the primary central row after observing the tenant, and fail closed to missing/awaiting (or a malformed-state error). Missing confirmed state is not proof of a legacy contract. Tenant selection must already be bound by trusted tenancy infrastructure.
- This is not an atomic read across two databases. Future writers need scoped permissions, an audited confirmation path, versioned tenant promotion and rollback/compensation. Host authorization/lease issuance must still enforce runtime subscription validity and coordinate against publication changes across resource writes. No grants or offline fallback may be based on this observation alone.
- Neither migration should be run outside disposable tests without separate deployment approval. Do not drop populated confirmation history during rollback. No actual migration was applied to a customer database.
