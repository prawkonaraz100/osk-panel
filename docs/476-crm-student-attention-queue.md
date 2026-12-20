# 476. CRM student attention queue

## Goal

Extend the existing office contact queue with actionable student-course work: courses that have no net credited training hours and courses whose formal training documents are missing or need regeneration. The queue is a read-only projection of canonical records, not a second source of truth.

## Queue semantics

- A course is marked **Brak zaliczonych godzin** when the net sum of its append-only `training_hour_ledger_entries.minutes` is zero or negative. Declared requirements alone do not count as delivered training.
- Formal document issues use the canonical `FormalTrainingDocumentService::dashboardFreshnessForCourse` evidence check for the training record card and theory delivery journal. Only `missing` and `regeneration_required` are actionable.
- A freshness check that returns `unavailable` is shown as a warning and is never misreported as a due or overdue document.
- The current formal student-document model has no authoritative due-date field. The queue therefore does not invent a deadline; it surfaces missing/stale evidence states instead.
- The server filters before pagination and reports the OSK timezone and as-of instant.

## Access and isolation

The endpoint requires `sales_leads.view` and intersects the existing visibility scopes for `students.view`, `courses.view`, `training_sessions.view` and `formal_documents.view`. Assigned-student restrictions are intersected, not unioned. If any required permission is absent, the endpoint is denied. No role, permission or CRM activation is changed.

The queue uses existing course, student, ledger and document evidence. It does not expose PESEL, PKK, document hashes, file IDs or signed-scan data. Every row opens the canonical student profile with the course selected; any document regeneration remains subject to the existing document permissions and workflow.

## Operator behavior

The CRM contact queue workspace includes server-filtered views for student attention items, courses with no credited hours, documents requiring preparation and scheduling gaps. Each row shows the student, course category/stage and exact reason. The scheduling action opens the calendar's existing quick next-lesson planner with the exact student and course preselected; it does not merely navigate to the student profile. Refresh and pagination do not mutate student, course or document state.

The scheduling handoff is specified in `docs/506-crm-attention-queue-next-lesson-handoff.md`.

## Boundaries

No new table or migration, no document auto-generation, no attendance changes, no contact/message sending, no SMS/e-mail/push, no external provider, no automatic CRM activation, no production/demo deployment or PKK/PWPW change. CRM remains **NIE WYDAWAĆ** and A21 remains `BLOCKED_EXTERNAL_EVIDENCE`.

## Verification

- PostgreSQL feature coverage verifies the no-credited-hours projection and default-deny behavior when `formal_documents.view` is missing.
- Chromium E2E verifies the queue appears only with explicit grants, server-side no-progress filtering and one-click course handoff.
- Implementation CI and API Contract Gate remain mandatory on the same final SHA.
