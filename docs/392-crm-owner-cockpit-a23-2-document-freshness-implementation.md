# A23.2 — owner cockpit formal-document freshness implementation

Status: implementation in progress on `feat/crm-owner-cockpit-a23-2-document-freshness`. CRM remains **NIE WYDAWAĆ** and A21 remains `BLOCKED_EXTERNAL_EVIDENCE`.

## Delivered behavior

The existing read-only `GET /api/v1/owner-cockpit` projection gains an optional `formal_document_freshness` domain. It reports exact aggregate freshness for the active organization's two canonical course documents:

- `training_record_card`
- `theory_delivery_journal`

The owner cockpit uses the existing `FormalDocumentFreshnessProjection` and `FormalTrainingDocumentService::dashboardFreshnessForCourse()`. It does not duplicate the evidence source list, rebuild hashes in the owner module, or infer freshness from document-row presence.

## Authorization and data boundary

- The domain is omitted (`null`) unless the active membership currently has `formal_documents.view` and the canonical `StudentCourseScopeAuthorizer` can resolve its current visibility.
- Organization and assigned-student scope are preserved by the existing projection; no owner auto-grant, role preset, new permission or CRM activation is introduced.
- Only aggregate counts are returned. Student, course, document, revision, asset identifiers, hashes and row-level details are not exposed.
- The active-course population excludes archived students and cancelled, completed or interrupted enrollments. Counts are distinct course enrollments and explicitly non-additive.
- Missing approved revisions, stale evidence and unavailable evidence sources remain separate states. Unavailable is never converted to zero, missing or stale.
- The report captures one UTC `as_of` instant and carries the organization's IANA timezone.
- Reads do not append formal-document events, audit/outbox records, notifications or regeneration events. No approval, generation, regeneration, delivery, print, sign or upload operation is triggered.

## UI

The owner cockpit displays per-document counts for fresh, missing, regeneration-required and unavailable states, plus the active population and course-level summary counts. It links only to the existing `/kursanci` workspace. The domain has its own unavailable state and isolated retry through `?domain=formal_document_freshness`; other cockpit domains are not reloaded or hidden by a document freshness failure.

## Verification

- PostgreSQL feature coverage verifies the active-course aggregate, missing-document classification, default-deny and permission revocation, isolated API projection, aggregate-only output and absence of formal-document event/document writes.
- Chromium coverage verifies default-deny visibility, authorized card rendering, zero-count semantics and domain-local unavailable/retry behavior.
- API contract, screen specification and implementation traceability are updated.
- Merge remains blocked until full Implementation CI and API Contract Gate both succeed on the same final commit SHA.

## Explicitly out of scope

No student-level drill-down, approval/generation/delivery workflow, new endpoint, table, migration, job, provider, alert threshold, escalation, automatic follow-up, SMS/e-mail/push, paid integration, AI, production/demo deployment, PKK/PWPW work or A21 evidence change.
