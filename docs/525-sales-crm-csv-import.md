# Sales CRM — lead acquisition and conversion design

Status: implementation contract and active schema authority for the first Sales CRM vertical slice. Database authority: `specs/database/sales-crm-leads-extension.yml`. API contract: `specs/api/paths/sales-crm-leads.yaml`, registered in `specs/api/openapi-v1.yaml`. New permissions are catalogued in `specs/security/permissions.yml` and remain default-deny for existing memberships. Product direction: build a strong OSK CRM first; AI, predictive scoring and automated marketing remain out of scope. This design does not authorize deployment or change production/legal/PKK/PWPW boundaries.

## Goal

Give an OSK a reliable workflow from first enquiry to formal course enrolment without creating a premature Student record or losing follow-up responsibility. A lead is a prospective customer; a Student is a formal OSK record. Conversion is explicit, audited and atomic.

## Slice boundary

Included: tenant-scoped lead register with search, filters, stable pagination and status pipeline; create/edit enquiry, contact details, source, requested category/location, notes and assigned responsible staff member; explicit status transitions and loss/withdrawal reasons; follow-up tasks with due date, owner, completion and overdue projection; lead activity timeline based on immutable audit/domain events; explicit conversion to an existing or newly created Student, with optional course enrolment only through the existing canonical course command; duplicate candidate warnings and safe operator-directed resolution.

Excluded: public forms, integrations, mass email/SMS, campaign automation, call recording, automatic marketing, quotes/contracts/payments, AI scoring/enrichment; modifying Student/CourseEnrollment lifecycle; automatic merges or background conversion; PKK/PWPW integration.

## Domain and lifecycle

SalesLead is a tenant-owned entity with UUIDv7 identity and optimistic version. Fields: id, organization_id, first_name, last_name, nullable phone/email/preferred_contact_channel/requested_category_id/preferred_location_id/source_code/assigned_membership_id/next_follow_up_at/lost_reason_code/converted_student_id, status, created_by_membership_id, created_at, updated_at and archived_at.

At least one contact channel (phone or email) is required. Normalize phone/email for comparison; preserve operator-entered display form. Duplicate candidates are computed only inside the active organization and are advisory. A match never blocks an authorized operator from recording a distinct person; never merge automatically.

Statuses: new, contacted, qualified, offer_sent, enrolled, lost, withdrawn. Transitions are commands, not arbitrary status updates. The implemented transition graph is new -> contacted/qualified/lost/withdrawn; contacted -> qualified/offer_sent/lost/withdrawn; qualified -> contacted/offer_sent/lost/withdrawn; offer_sent -> qualified/lost/withdrawn; lost/withdrawn -> new; enrolled is terminal and is reached only by successful conversion. `lost` requires one of competitor, not_interested, price, schedule, unreachable or other. `withdrawn` requires requested_no_contact, duplicate_enquiry or other and suppresses non-essential follow-up. Reopening requires one of new_information, operator_reopened or other, explicit transition permission and immutable audit/lifecycle evidence. Other transitions reject a reason code.

Conversion is a single idempotent command under a database transaction: revalidate active membership, permission, tenant and lead version; lock lead and selected existing student in deterministic order; require explicit operator choice to create a new Student or attach to a specific existing Student; create/attach through existing canonical service; optionally create a course only when separately supplied and authorized; bind lead to exactly one student and set enrolled; write audit/domain/outbox records in the same transaction. Replays with the same key return the same safe result; same key/different payload conflicts. No license, exam, payment, learning account or PKK state is created implicitly. When a lead has `requested_category_id`, the operator must explicitly confirm an active category during conversion; the original requested category remains unchanged on the lead, and both requested and confirmed IDs are recorded in the same atomic conversion audit. The confirmation applies to both create and attach modes and is not a course enrolment or a substitute for the canonical course command. After successful conversion, an operator with `students.view` and `courses.create` may follow the explicit CourseEnrollment handoff link. The canonical student course workspace validates that the confirmed category code is still active and preselects it in the existing course form; all other required course fields remain operator-entered, and the course is persisted only by the existing explicit CourseEnrollment submit command. No course is created by lead conversion.

## Follow-up tasks

SalesLeadTask is tenant-owned and linked to exactly one lead. Fields: UUIDv7, organization, lead, title, due_at, status (open/completed/cancelled), assigned membership, created_by membership, completed_at, version and timestamps. Tasks cannot outlive or cross the tenant of their lead. Completion/cancellation is audited. Due/overdue is a projection computed against organization timezone; stored timestamps remain UTC. A withdrawn/lost lead cannot receive a new non-essential follow-up task unless explicitly reopened.

## Privacy and consent

Store only contact information necessary to respond to the enquiry. Operational response to an enquiry is distinct from optional marketing consent. Marketing consent is explicit, purpose-specific, versioned and false/absent by default. Record evidence only when granted: purpose, channel, wording/version, timestamp, source and actor/context. Never infer consent from providing a phone number or asking about a course. Provide explicit contact restriction/withdrawal and honor it in future communication slices. No mass messaging in this slice. No marketing contact without valid consent and separately approved delivery policy. Retention/deletion must follow approved legal retention policy; do not invent a fixed period in code. Support anonymization/erasure only after legal holds and links to formal student records are resolved. Do not store PESEL, PKK, health data or identity documents on a lead.

## Authorization

Add default-deny permissions: sales_leads.view, sales_leads.create, sales_leads.edit, sales_leads.assign, sales_leads.transition, sales_leads.convert, sales_leads.archive, sales_lead_tasks.view, sales_lead_tasks.manage. Every request resolves active organization membership and checks tenant before permission scopes. Default role templates grant no new permission until explicitly reviewed/reapplied. Data scope is per permission; organization and assigned-lead scope may be supported, but missing scope denies. Conversion also requires existing students.create or students.view/students.edit as appropriate and course permission for any optional course command.

## API proposal

- GET /api/v1/sales/leads — q, status[], assigned_membership_id, due/overdue filters, stable pagination and whitelisted sort.
- POST /api/v1/sales/leads — Idempotency-Key; create lead.
- GET /api/v1/sales/leads/{leadId} — safe detail and activity projection.
- PATCH /api/v1/sales/leads/{leadId} — If-Match; editable contact and qualification fields only.
- POST /api/v1/sales/leads/{leadId}/assign — If-Match + Idempotency-Key.
- POST /api/v1/sales/leads/{leadId}/transitions — If-Match + Idempotency-Key; explicit target and required reason.
- POST /api/v1/sales/leads/{leadId}/convert — If-Match + Idempotency-Key; explicit create-or-attach choice.
- GET/POST /api/v1/sales/leads/{leadId}/tasks and POST task complete/cancel commands.
- GET /api/v1/sales/leads/{leadId}/duplicate-candidates — minimal candidate fields, tenant-only.

All endpoints use standard error envelopes, request correlation, tenant scoping, optimistic concurrency and idempotency. No client-supplied organization_id, student_id authority or price/consent authority.

## Persistence and audit

Use additive PostgreSQL controlled migration phases; do not edit prior migration history. Every tenant-owned row carries organization_id; composite tenant FKs prevent cross-organization references. Keep lifecycle/activity history immutable. State changes and audit/domain/outbox records commit atomically. Use unique constraints to ensure one lead conversion and one task identity; avoid uniqueness constraints that make legitimate shared family phone/email impossible. Index tenant/status/created_at, tenant/assigned/status, tenant/next_follow_up_at and normalized contact lookup. Contact normalization and dedupe are tenant-local; no raw global hashes.

## Acceptance

- cross-tenant lead/task IDs return same not-found behavior as unknown IDs;
- every operation denies missing permissions and suspended membership;
- scope restrictions are applied after tenant validation;
- invalid state transitions and missing loss reasons fail without writes;
- concurrent edits use If-Match and return safe 409 without lost updates;
- duplicate create/conversion retries are idempotent; same key/different payload conflicts;
- two concurrent conversions of one lead produce exactly one Student binding;
- conversion to existing Student requires explicit selection and same-tenant authorization;
- conversion does not duplicate Student, learning account, course, license, exam, payment or PKK records;
- withdrawn lead blocks non-essential follow-up and does not create marketing consent;
- tasks are tenant/lead scoped and cannot attach to foreign lead;
- audit/outbox failure rolls back business mutation;
- browser E2E covers enquiry → assign → follow-up → qualify → explicit conversion → existing Student profile;
- all fixtures are synthetic; no production/demo writes.

## Delivery sequence

1. Approve domain/security/API/screen design and update canonical permission and migration plans.
2. Implement controlled schema + backend commands and PostgreSQL tests.
3. Add OpenAPI and contract gate traceability.
4. Add lead list/detail/create/edit/task/pipeline Vue workspace.
5. Add conversion E2E and run full exact-head CI.
6. Only then consider public enquiry forms or communication providers.


## CSV import — operator-reviewed intake

The current CRM has no import endpoint or CSV workflow. The UI offers a bounded UTF-8 CSV intake of at most 50 rows using `first_name,last_name,phone,email,preferred_contact_channel,source_code`.

Before any write, each valid row is checked against the existing tenant-scoped lead register using the server-side search endpoint. Phone values are normalized and email matching is case-insensitive. Exact matches and repeated rows in the same file are marked as duplicates and excluded by default; an operator may explicitly select a duplicate to create a separate lead. No records are merged.

The operator confirms the selected rows. Each row is then created through the existing single-lead command, with its own stable idempotency key. A failed row remains available for retry with that same key; successful rows are not replayed. Existing server validation, tenant authorization, audit and outbox behavior remain authoritative. No student, course, consent, follow-up task or lifecycle transition is created by import.

No new permission is introduced: both existing `sales_leads.view` and `sales_leads.create` are required, so default-deny behavior is unchanged.
