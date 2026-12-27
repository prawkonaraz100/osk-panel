# Calendar recurring driving lesson series lifecycle

Status: implementation in progress; PR #618. CRM remains NOT FOR RELEASE. A17 remains OPEN and A21 remains BLOCKED_EXTERNAL_EVIDENCE.

## Operational gap

The current recurring-series command creates 2–12 weeks of practical lessons atomically, but it does not persist a durable series identity. Each generated TrainingSession is subsequently managed as an unrelated lesson. The office cannot inspect, safely adjust, or cancel the remaining occurrences as one recurring plan. This makes routine changes (instructor schedule changes, course pauses, vehicle unavailability) require repeated per-lesson edits and creates avoidable operational work.

## Product scope

1. Persist a tenant-scoped recurring-series aggregate and immutable occurrence membership linked to canonical TrainingSession rows. Preserve the existing create contract and existing historical rows; legacy lessons are not guessed into a series.
2. Expose authorized series detail with the series definition and current occurrence state, filtered by existing calendar/course/resource visibility.
3. Add a read-only preview for a future-occurrence change. Preview identifies exact affected occurrences, current versions, requested local wall-clock changes, eligibility, and blockers. It must not write or reserve resources.
4. Support explicit confirmation of a reviewed series change. Revalidate tenant, actor, grants, course state, TrainingSession versions, organization-local timezone semantics, active instructor/vehicle/location, document readiness, and all canonical resource claims under transaction/locks. The series update must be all-or-nothing on conflict.
5. Support explicit cancellation of selected future, still-planned occurrences with a non-empty reason, current versions, immutable lifecycle history, and per-occurrence audit. Completed, attended, already cancelled, interrupted, or past occurrences are immutable and excluded/rejected explicitly.
6. Make retries idempotent and reject reuse of an idempotency key with a different actor, series, selection, versions, or payload.
7. Add a focused office UI flow: open series, review occurrence list, preview schedule changes/cancellation, inspect blockers and exact count, confirm once, and see the authoritative result.
8. Add PostgreSQL feature/policy tests and real Chromium coverage, plus Stage-5 migration plan/registry, database/security/OpenAPI contracts, traceability, and operator documentation.

## Domain invariants

- A series and every occurrence belong to exactly one organization; composite tenant foreign keys prevent cross-tenant association.
- TrainingSession remains the canonical lesson record. The series is grouping/scheduling metadata only; it never duplicates attendance, claims, lifecycle, or training-hour evidence.
- A series edit may affect only future planned practical sessions with no attendance or terminal lifecycle state.
- Occurrence dates preserve the active organization's IANA timezone and local weekday/clock; DST gaps and repeated local minutes are rejected for affected dates.
- Resource claims remain owned by canonical TrainingSession rows. Existing ScheduleClaimService/PostgreSQL exclusion constraints remain authoritative.
- Preview is advisory and side-effect free. Confirmation revalidates every affected occurrence and commits atomically.
- Cancellation uses the existing versioned CourseEnrollment/TrainingSession lifecycle command and records a non-empty reason. No direct timestamp mutation.
- No notifications are sent; no external provider is introduced.

## Explicit non-goals

No SMS, e-mail, push, paid providers, payments, auto-publication, learner booking, AI scheduling, automatic OSK activation, default grants, production or demo operation. Do not change A17 OPEN or A21 BLOCKED_EXTERNAL_EVIDENCE. CRM remains NOT FOR RELEASE.

## Acceptance

- Tenant isolation, active membership and default-deny grants at detail, preview and execution.
- Series creation persists identity and exact occurrence membership without changing legacy one-off lessons.
- Mixed series containing completed, cancelled, interrupted, stale, and future planned occurrences cannot rewrite historical records.
- Preview reports exact changes and blockers without writes or claims.
- Successful confirmed edit updates only eligible occurrences and their versioned audit trail; any conflict rolls back the complete requested change.
- Cancellation requires reason and expected versions, uses canonical lifecycle services, and is idempotent.
- Parallel identical requests create one effect; different payload under the same key conflicts.
- Chromium verifies the complete office workflow, including stale preview, mixed states, no pre-confirmation mutation, successful execution and authoritative refreshed calendar projection.
- Implementation CI and API Contract Gate both succeed on the same final commit SHA before Ready/merge.
