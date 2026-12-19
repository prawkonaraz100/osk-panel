# CRM A38B — file-library security closure

**Status: IN PROGRESS · CRM NIE WYDAWAĆ**

## Scope recovered from repository history

This specification is restored from the last committed version at `1e9ccfc7bfbf7d5149e53c0715492aa7dee50028` and cross-checked against current code/tests. Scope is limited to the existing purpose-bound UploadsAssets flow. No CRM notes, new file purposes, new permissions, storage provider, retention/deletion policy, arbitrary download endpoint, or user-facing file library is inferred.

## Acceptance boundary

- Reservations remain tenant-owned; another OSK cannot read or complete a reservation by knowing its UUID.
- Completion revalidates the active session and exact parent scope; stale, archived, reassigned or revoked access fails closed.
- Expired reservations cannot become ready; cleanup is deterministic, bounded and retry-safe.
- Concurrent/replayed completion cannot duplicate an asset or replace a verified ready object.
- Object read, materialization, verification and database transition failures never leave a falsely-ready row or orphaned final object.
- File-operation audit/domain-event/outbox payloads contain approved metadata only, never bytes, credentials, signed URLs or raw personal content.
- Tests use synthetic data and the existing local S3-compatible CI service.

## Explicit non-goals

No notes/body field, CRM attachment UI, new file purposes, arbitrary download endpoint, third-party provider, SMS/e-mail/push, paid service, automatic grants, OSK activation, production/demo operation or PKK/PWPW change. No destructive migration or inferred retention period. Owner decisions B2/B3/B13 remain reserved.

## Existing evidence in main

- Parent permission revocation after presign is rechecked at completion; the reservation remains pending and no final object is promoted.
- Missing reservation objects are retryable; restoring bytes and retrying with a fresh idempotency key completes the same reservation.
- PostgreSQL failure injection before pending-to-ready proves rollback, pending reservation preservation and final-object cleanup.
- AtomicAuditOutbox validates safe metadata shapes: `scopes` are sequential name lists; `fields` are name lists or safe bounded scalar maps; nested values, sensitive keys, URLs and encoded file-like values are rejected. `pesel_changed` is an explicit safe marker; raw PESEL remains rejected.
- Storage availability/read failures, partial materialization writes and final-object verification read failures remain retryable and preserve the reservation.
- PR #482 adds bounded `uploads:reservations:expire` plus a 15-minute scheduler. It locks/rechecks expired pending rows, validates tenant-bound reservation keys, deletes temporary objects before marking rejected, and leaves failures retryable. Ready assets and fresh reservations are excluded.

## Verified remaining gaps

The current `UploadAssetService` and `UploadReservationCleanupService` do not invoke `AtomicAuditOutbox`. `FoundationReferenceCatalogSeeder::AUDIT_POLICIES` has no upload lifecycle actions. Thus global audit payload hardening is present, but upload reservation/finalization/rejection/cleanup events are not yet proven to be recorded.

The current tree also has no standalone CRM file-library listing, preview or recovery UI/API. This absence does not authorize an arbitrary download endpoint or new CRM attachment UI. Such a surface needs a separate product/security contract.

## Required next implementation slice

Add metadata-only audit/domain-event/outbox records for existing reservation, successful finalization, rejection and scheduled expiry transitions. Use existing organization/system actor methods and `resources.lifecycle.v1`; keep the business state and audit/outbox intent atomic. Add current action-policy rows through `FoundationReferenceCatalogSeeder` and PostgreSQL tests for event coupling, metadata redaction, tenant context and cleanup retry. No new UI or storage operation is implied.

## Release boundary

A38B remains **IN PROGRESS** until lifecycle audit evidence and the remaining file-library review are complete. CRM remains **NIE WYDAWAĆ**. No production/demo deployment or automatic activation for any OSK.
