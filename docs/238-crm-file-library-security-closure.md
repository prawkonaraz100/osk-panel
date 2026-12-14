# CRM A38B — file-library security closure

**Status: IN PROGRESS · CRM NIE WYDAWAĆ**

## Why this package

The CRM release review keeps A38B open after the first two audit-hardening steps. The remaining repository gap is evidence for the file-library boundary: tenant isolation, current authorization at completion, reservation expiry/recovery, immutable ready assets, and safe failure behavior. This package is deliberately limited to the existing UploadsAssets module and its current purpose-bound upload flows. It does not introduce CRM notes, new file purposes, new permissions, a storage provider, or a retention/deletion policy.

## Acceptance boundary

- A reservation created by one OSK is not readable or completable from another OSK, even when its UUID is known.
- Completion revalidates the active session and the current parent resource scope; stale, archived, reassigned, or revoked access must fail closed without promoting an asset to ready.
- Expired reservations cannot be materialized; their state and object cleanup are deterministic and retry-safe.
- Concurrent/replayed completion cannot create duplicate assets or replace a previously verified ready object.
- Failures during object read, materialization, verification, or database commit leave no falsely-ready database row and no orphaned final object.
- Audit, domain-event and outbox payloads for file operations contain only approved metadata and never file bytes, credentials, signed URLs, or raw personal content.
- Tests use the existing local S3-compatible CI service and synthetic data only.

## Explicit non-goals

No notes/body field, CRM attachment UI, new file purposes, arbitrary file download endpoint, third-party provider, SMS/e-mail/push, paid service, automatic grants, OSK activation, production/demo operation, or PKK/PWPW change. No destructive migration or inferred retention period. Any policy decision in review items B2/B3/B13 remains reserved to the owner.

## Required evidence

- PostgreSQL runtime tests for tenant, scope, expiry, retry, concurrency and rollback boundaries.
- Browser coverage only if the package changes an existing user-visible file flow; otherwise do not invent a UI surface.
- Existing Pint, PHPStan, frontend, contract/traceability, secret-scan, browser-e2e and API Contract Gate remain mandatory.
- Update A38B traceability and the whole-product release review only when the acceptance tests prove the corresponding behavior.

## Release boundary

This work is repository hardening only. CRM remains **NIE WYDAWAĆ**. No production/demo deployment and no automatic activation for any OSK.
