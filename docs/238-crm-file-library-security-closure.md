# CRM A38B — file-library security closure

**Status: CLOSED — existing purpose-bound upload boundary verified · CRM NIE WYDAWAĆ**

## Scope recovered from repository history

This closure is limited to the existing purpose-bound UploadsAssets flow. It does not create CRM notes, new file purposes, new permissions, a storage provider, a retention/deletion policy, arbitrary download endpoints, or a user-facing file library.

## Acceptance boundary and verified implementation

- Reservations remain tenant-owned; another OSK cannot read or complete a reservation by knowing its UUID.
- Completion revalidates the active session and exact parent scope; stale, archived, reassigned or revoked access fails closed.
- Expired reservations cannot become ready; cleanup is deterministic, bounded and retry-safe.
- Concurrent/replayed completion cannot duplicate an asset or replace a verified ready object.
- Object read, materialization, verification and database transition failures never leave a falsely-ready row or orphaned final object.
- File-operation audit/domain-event/outbox payloads contain approved metadata only, never bytes, credentials, signed URLs or raw personal content.
- Tests use synthetic data and the existing local S3-compatible CI service.
- Reservation creation, verified finalization, validation rejection and scheduled expiry persist metadata-only audit, domain-event and outbox intent atomically with the corresponding state transition. Organization actions use the active membership; scheduled expiry uses the system actor.

The implementation evidence is recorded in `tests/Feature/UploadAssetRuntimeTest.php`, `app/Modules/UploadsAssets/UploadAssetService.php`, `app/Modules/UploadsAssets/UploadReservationCleanupService.php`, `app/Modules/AuditNotification/AtomicAuditOutbox.php` and `database/seeders/FoundationReferenceCatalogSeeder.php`. The bounded expiry sweep is documented in `docs/482-crm-file-library-expired-reservation-cleanup-a38b.md`.

## Remaining file-library boundary review — 2026-12-20

The live route table was reviewed against the current UploadsAssets controller. The `api/v1/uploads` namespace exposes exactly two HTTP operations:

- `POST /api/v1/uploads/presign` — purpose-bound reservation creation;
- `POST /api/v1/uploads/{uploadId}/complete` — server-verified finalization.

There is no generic list, browse, preview, recovery, or arbitrary asset-download route in this namespace. A regression test, `UploadAssetRuntimeTest::test_uploads_namespace_exposes_only_purpose_bound_write_endpoints`, pins the exact method/path/controller surface so an unreviewed generic library endpoint cannot be added silently.

The existing formal-document file route remains a separate domain operation and is not a general-purpose file-assets download API. No standalone CRM file-library listing, preview or recovery UI/API is established or authorized by A38B. Any such surface requires a separate product/security contract, explicit scope and tests before implementation.

## Explicit non-goals

No notes/body field, CRM attachment UI, new file purposes, arbitrary download endpoint, third-party provider, SMS/e-mail/push, paid service, automatic grants, OSK activation, production/demo operation or PKK/PWPW change. No destructive migration or inferred retention period. Owner decisions B2/B3/B13 remain reserved.

## Release boundary

A38B's existing upload lifecycle security and audit scope is **CLOSED** by repository evidence. This does not release CRM, activate any OSK, authorize production/demo deployment, or change A17/A21. CRM remains **NIE WYDAWAĆ**; A21 remains **BLOCKED_EXTERNAL_EVIDENCE**.
