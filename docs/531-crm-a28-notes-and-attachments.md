# A28 — CRM notes and attachments

**Status: A28 implementation in progress on the dedicated feature branch; CRM remains NIE WYDAWAĆ.**

## Repository gap verified on main `1fa81505f38f708ad745709531b43fee2ec68d31`

The lead screen specification explicitly says the note field is deferred pending the former B3 decision and absent from the current API contract and operator form (`specs/screens/sales-crm-leads.yml`, `lead_fields`). There are no note tables, note controllers, note APIs, note UI components or note tests in the main tree.

The existing UploadsAssets implementation is only a purpose-bound transport:
- `UploadAssetService::CLIENT_UPLOAD_PURPOSES` contains formal signed scans, staff photos, vehicle photos and vehicle documents; no CRM attachment purpose.
- `UploadAssetController::presign` accepts only organization, staff_profile, vehicle and formal_training_document parents.
- `routes/web.php` exposes only upload reservation creation and completion; no CRM attachment list, delete or download operation.
- `docs/238-crm-file-library-security-closure.md` explicitly states that it does not create notes, new file purposes, CRM attachment UI, generic download or a user-facing file library.
- Existing lead retention/anonymization in `SalesLeadPrivacyService::anonymize` redacts lead fields and task titles but has no note/attachment data to redact.
- `specs/security/permissions.yml` has no CRM note or attachment permissions.

This branch therefore adds the missing CRM record-note and CRM attachment domain surfaces while reusing the existing tenant-bound upload verification/storage transport. It does not create a generic file library.

## Scope

Supported parent entities:
- `sales_lead` — `sales_leads`
- `student` — `students`
- `course_enrollment` — `course_enrollments` (the canonical course entity in this repository)

Notes are append-only records. Operators may add and explicitly redact a note; the content is never edited in place. Each add/redaction records actor membership, timestamp, request ID and a metadata-only audit event. The API never returns deleted note content.

Attachments reuse `file_assets`, purpose-bound reservations, MIME/content/hash validation, immutable ready objects, and local S3-compatible CI. The new `crm_attachment` purpose accepts only PDF, JPEG, PNG and WebP up to 15 MiB. Listing, download and deletion are parent-scoped; download streams bytes through the application and never returns a storage key, bucket, path or presigned GET URL.

## Authorization and tenant boundaries

New permissions `crm_notes.view`, `crm_notes.manage`, `crm_attachments.view`, and `crm_attachments.manage` are default-deny. No role, membership or school receives an automatic grant. Each operation also checks the existing entity permission and entity visibility:
- lead: `sales_leads.view` plus `sales_leads.edit` for mutation;
- student: `students.view` plus `students.edit` for mutation, resolved through the existing student scope authorizer;
- course: `courses.view` plus `courses.edit` for mutation, resolved through the existing course scope authorizer.

All queries include active organization identity and the exact parent ID. Cross-tenant or unauthorized parent lookups fail closed without confirming another tenant's record existence.

## Retention and lifecycle

- Archiving a lead/student/course does not silently destroy notes or attachments; archived parents are read-only and existing history remains available to authorized reviewers.
- Lead anonymization follows the existing explicit OSK retention policy and privacy-hold/open-task gates. It redacts note bodies and marks CRM attachments deleted, preserving metadata-only audit history. The attachment cleanup path is retry-safe and never exposes deleted files.
- Student/course archival follows existing reversible archive/cancel semantics; no inferred retention period is introduced.
- No automatic retention period is invented. No student/course formal documents, PKK evidence, exam evidence, audit rows or append-only lifecycle evidence are modified.

## UI and failure states

The lead detail panel gains a Notes and attachments section. Student and course detail panels expose the same shared section only when the corresponding new permissions and existing entity permissions are both present. The UI distinguishes loading, empty, retryable error, upload pending/rejected, and success states; it uses accessible labels, keyboard operation and responsive wrapping.

## Acceptance

PostgreSQL/runtime tests cover:
- absent grants deny read, add, upload, list, download and delete;
- explicit grants permit only the matching entity scope;
- tenant isolation for all three entity types;
- immutable note creation and audited redaction, including actor/time/request metadata;
- file MIME, content signature, declared/actual size, hash, filename and purpose/parent binding validation;
- no arbitrary path/key disclosure and no cross-tenant download;
- retry-safe deletion and no false ready/deleted state on storage failures;
- lead anonymization redacts notes and makes attachments unavailable while preserving metadata-only audit;
- archived parents are read-only; active student/course formal documents and evidence remain untouched.

Chromium tests cover add/redact note, upload/list/download/delete attachment, loading/empty/error states, responsive layout and keyboard accessibility.

## Non-goals

No external integrations or storage providers, no SMS/e-mail/push, no paid services, no auto-grants, no OSK feature activation, no production/demo deployment, no PKK/PWPW changes. CRM remains **NIE WYDAWAĆ**; A17 remains open; A21 remains **BLOCKED_EXTERNAL_EVIDENCE**.
