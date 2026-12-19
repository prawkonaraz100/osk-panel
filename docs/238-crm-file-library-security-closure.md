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


## Implementation evidence — parent grant revocation and transient storage recovery

The upload completion boundary now has PostgreSQL-backed regression coverage for two additional transitions:

- If the exact parent permission is revoked after presign and object upload but before completion, completion is denied. The reservation remains pending, no ready timestamp is written, the temporary object is not promoted, and no final asset object appears.
- If the reservation object is temporarily absent at completion, the API returns a conflict without promoting or rejecting the asset. Restoring the verified bytes and retrying with a fresh idempotency key completes the same reservation exactly once and verifies the final object hash.

Acceptance remains **IN PROGRESS** until the full UploadsAssets failure-injection, cleanup, concurrency and payload-boundary evidence is complete. These tests do not close A38B or authorize CRM release.


## Additional failure-injection evidence — database transition failure

A PostgreSQL trigger injected immediately before the `pending → ready` update forces the database transaction to fail after the verified bytes have been materialized at the final object key. The regression requires the transaction to roll back, the reservation row to remain pending and bound to its reservation key, the temporary reservation object to remain available for a safe retry, and the final object to be removed. This closes only the database-transition rollback case; it does not close the remaining audit/outbox payload-boundary or other storage failure-injection evidence.

## Additional A38B evidence — audit metadata payload boundary

The shared atomic audit/outbox writer validates each payload shape by contract: `scopes` are sequential name lists; `fields` may be a sequential list of names or a map of safe field names to bounded scalar snapshots. Nested values, sensitive field names, URLs, oversized values and encoded file-like values are rejected. A field-name marker `pesel_changed` is explicitly permitted because it records only that the encrypted identifier changed; raw `pesel` metadata remains rejected. This distinguishes a safe change marker from a sensitive payload key instead of treating every occurrence of a sensitive term as the same data shape. Organization-settings audit entries record changed field names only, not serialized policy contents.

The audit/outbox contract review covered all module service classes that invoke the shared writer: staff and student identity handling, CRM lifecycle/privacy/consent, formal documents, organization settings and authorization scopes, calendar availability/session/learner booking, resources, finance, commerce, learning access, internal exams, registration and account closure. The writer is the sole application persistence boundary for the paired `audit_logs` / `domain_events` / `outbox_messages` records; the outbox envelope itself contains only event identifiers/type and the organization or actor reference. Existing caller payloads use metadata-name lists, bounded scalar snapshots, state/version markers, and scoped authorization names; no caller should serialize document bytes, signed URLs, raw identifiers, or arbitrary nested objects.

PostgreSQL regression coverage proves legitimate scalar field maps and the `pesel_changed` marker remain accepted, raw `pesel` and credentials remain rejected, and hostile field names, signed URLs, raw document-content keys, encoded file bytes, nested values, non-list values and sparse lists are rejected before any audit log, domain event or outbox row is written. Associative snapshot assertions are key-order independent while preserving strict value equality. This closes only the audit metadata contract regression; A38B remains IN PROGRESS pending remaining storage failure-injection and broader logging/recovery evidence.


## Additional failure-injection evidence — transient object-storage failures

Completion now treats failures while checking or reading the reservation object as retryable conflicts. The reservation remains pending and bound to its original key; no ready state or final object is created. Materialization write failures and final-object verification read failures are also returned as retryable conflicts. If a final object may have been partially written, cleanup is attempted while preserving the original failure; PostgreSQL evidence verifies that a partial final object is removed and the original reservation remains available.

The new regressions inject failures at reservation availability lookup, reservation read, final-object write (after a partial object is written), and final-object verification read. Each asserts the API conflict, pending database state, null ready_at, reservation preservation and absence of a final object. This closes the tested transient storage read/materialization paths only. A38B remains IN PROGRESS pending the broader logging, recovery and remaining file-library review; CRM remains NIE WYDAWAĆ.


## A38B implementation evidence — abandoned reservation cleanup

PR #482 adds the bounded `uploads:reservations:expire` command and a 15-minute scheduler. It processes only expired pending reservation rows, locks and rechecks each row, validates the tenant-bound reservation key, deletes the temporary object, then marks the row rejected. Storage failures leave the reservation pending for retry. Ready assets and fresh pending reservations are excluded. PostgreSQL/S3-compatible tests cover cleanup, preservation and retry after a failed deletion. This closes only the abandoned-reservation cleanup slice; A38B remains open for broader logging, recovery and remaining file-library review.
