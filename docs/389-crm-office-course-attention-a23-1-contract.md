# A23.1 — office course-attention dashboard contract

**Status: implementation contract. CRM remains NIE WYDAWAĆ; A21 remains BLOCKED_EXTERNAL_EVIDENCE.**

## Goal

Extend the existing main dashboard with one read-only, organization-scoped operational attention summary for the office. It complements (does not replace) the canonical course progress report and calendar. It surfaces factual course/scheduling gaps that currently require the operator to discover them by opening multiple workspaces.

This slice covers active course progress and practical scheduling. Formal-document freshness is deliberately deferred to a separate contract: the current formal-document authority computes evidence freshness per course, and a dashboard aggregate must not approximate it from document row presence alone.

## Included metrics

All counts are distinct active course enrollments, not students or raw events. A course can appear in more than one metric; the card must say so.

1. **No upcoming practical lesson** — active, non-archived course enrollments with no planned practical training session whose start is at or after the report's single captured UTC instant.
2. **Unfinished past sessions** — active course enrollments with at least one planned training session whose ends_at is at or before that same captured UTC instant. Count courses, not sessions; display the number of affected courses.
3. **No confirmed attendance** — active course enrollments with no completed training session having a present attendance record with both confirmed_at and confirmed_by_user_id non-null.
4. **Exam requirements outstanding** — active courses whose single current training_requirement_profiles row and rule-set authority are valid, which require at least one internal exam part, and for which at least one required part lacks matching immutable passing evidence (status=passed and internal_exam_results.passed=true for the same attempt). Inconsistent/missing evidence is not a failure; it is separately reported as unavailable evidence.
5. **Requirements profile needs review** — active courses with zero or multiple current profiles, a profile revision that differs from course_enrollments.requirements_revision, or an unavailable referenced rule set. Do not silently classify these as completed or failed.

The response also includes as_of (one UTC instant), the organization's IANA timezone, available state and explicit per-metric counts. Zero is returned only after all required sources for that metric have been verified readable. Missing schema, query failure or invalid evidence yields unavailable, never zero.

## Source and calculation rules

- Canonical sources: course_enrollments, students, training_sessions, training_session_attendance, training_requirement_profiles, training_requirement_rule_sets, internal_exam_attempts, internal_exam_results.
- Organization scope is always derived from the active session membership. Every join includes organization identity; never accept an organization ID from the client.
- Use one captured UTC as_of instant for every metric. Future practical sessions are selected with starts_at >= as_of; unfinished sessions use ends_at <= as_of.
- A course is active only when its student is not archived and the course has no cancelled_at, completed_at or interrupted_at. Interrupted courses are not silently mixed with active operational work.
- Attendance means only confirmed present attendance on a completed session. Planned, cancelled, absent, unconfirmed or unverified attendance does not count.
- Exam passing evidence is attempt-specific and immutable. Never infer a pass from a current status without its matching result, nor recalculate from the current question bank.
- Requirements profile diagnostics are separate from outstanding training/exam requirements. Stale or inconsistent profiles are unavailable/review work, not an exam failure.
- Counts are not additive: one course can legitimately appear in multiple metrics.

## Authorization and privacy

- The domain is visible only when the current active membership has all existing organization-scoped read permissions needed by the canonical progress report: students.view, courses.view, exams.view, and training_sessions.view.
- Reuse the existing course/student scope restrictions. Where a role is limited to assigned students, intersect all four visibility scopes; never broaden to the whole organization because one permission is unrestricted.
- Recheck active membership and permissions on every dashboard request. Revocation or membership switch immediately hides the domain.
- No new permission, role preset, automatic grant, owner auto-grant, or CRM activation.
- Aggregate-only response: no student names, student/course IDs, instructor/vehicle IDs, exam attempt IDs, or row-level data.
- The main dashboard remains available if the domain is denied or unavailable. No cross-domain failure may hide licenses, inventory, activity, calendar or sales work queue.

## API and UI behavior

- Extend only the existing GET /api/v1/dashboard response with optional course_attention; do not add an endpoint or persistence.
- The dashboard card has independent loading, unavailable, empty, and retry states. Retry repeats only the dashboard read; no mutation or notification is triggered.
- Show counts with explicit labels and the as_of timestamp. Do not label any metric as an alarm, deadline breach, risk score, or automatic priority.
- Links may navigate to existing course progress report /kursanci and calendar /kalendarz; no new write actions are introduced.
- When permission is missing, omit the card and its navigation entirely, without a count or denial detail that leaks record existence.

## Exclusions

Formal-document freshness and delivery state; debt/receivables warnings; thresholds, escalation, prioritization or automated follow-up; student names or drill-down payloads; new tables/migrations/endpoints/jobs; role changes or auto-grants; SMS/e-mail/push; paid providers; AI/scoring; production/demo deployment; PKK/PWPW; any change to A21 evidence.

## Acceptance

1. PostgreSQL tests cover every metric, distinct-course semantics, overlap between metrics, exact as_of boundaries, tenant isolation, assigned-student scope intersection, interrupted/cancelled/completed exclusions and confirmed-attendance semantics.
2. Exam tests cover matching immutable result, invalidated/technical-abort/missing/inconsistent evidence and required versus non-required parts.
3. Requirement-profile tests cover missing, duplicate, stale revision and missing rule-set authority as review/unavailable, not zero or failed.
4. Permission tests prove independent visibility, denial after revocation, membership switch and no information leakage when any required permission is missing.
5. Chromium verifies card visibility, all metric labels, unavailable versus zero, independent retry, accessible status, timestamp and absence of row-level identifiers.
6. API contract, screen spec and traceability are updated. Full Implementation CI and API Contract Gate must pass on the same final SHA before merge.

No release decision is implied by this contract or its implementation.
