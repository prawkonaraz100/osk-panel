# A41 — calendar-first instructor availability operations

Status: implementation contract. This contract defines one complete operator workflow using the existing weekly-template and absence authorities. It does not grant access or activate learner booking.

## Problem

The calendar already renders a read-only weekly availability/absence overlay and the backend already exposes audited weekly-template and absence commands. The reusable editors exist as Vue components, but they are not composed into the calendar workspace. An operator must leave the schedule context to change the instructor's recurring availability or absence intervals, then return and reconstruct the week.

## Goal

Manage an instructor's weekly working pattern and dated absences directly from the calendar's instructor-week lane, while retaining the existing server-side authorization, audit, timezone and conflict rules.

## Scope

- Add a calendar-first availability operations section for the selected instructor.
- Reuse the existing `WeeklyTemplateEditor` and `InstructorAbsenceEditor` components and existing API commands:
  - `GET/PUT /api/v1/instructors/{instructorId}/weekly-template`
  - `POST /api/v1/instructors/{instructorId}/weekly-template/generate`
  - `GET/PUT /api/v1/instructors/{instructorId}/absences`
- Keep the seven-day overlay visible in the selected instructor's week view; refresh it and calendar events after a successful change.
- Show explicit loading, forbidden, validation/conflict, stale-data and success states. A failed request must never be rendered as an empty schedule.
- Preserve unsaved edits when the operator changes the selected instructor only after an explicit discard confirmation; never silently lose a dirty draft.
- Use the active OSK IANA timezone for all displayed and entered local times. Preserve original instants when an unchanged repeated local time occurs during a DST fold; ambiguous newly entered local times fail closed.
- The weekly template is a recurrence rule only. Saving it does not create availability slots, reservations or learner-facing offers. Generating slots is a separate explicit action and must retain the existing confirmation and idempotency behavior.
- Absence changes never silently cancel or move existing reservations. The existing server command rejects an absence that overlaps published/booked availability or resource claims; present the conflict and require the operator to resolve those items explicitly first.
- Keep existing permission `calendar.publish_student_slots` as the sole write authority for these editors. No new permission, role preset, grant, owner bypass or default change. The server rechecks membership and instructor scope on every read/write; UI visibility is not authorization.
- No notifications, SMS, e-mail, push, paid provider, payments, production/demo deployment, learner-booking activation, PKK/PWPW or CRM release.

## Acceptance

1. An authorized owner/admin or explicitly scoped staff member can open the selected instructor's weekly template from the instructor-week calendar and load the exact saved intervals.
2. Add/edit/remove intervals, save and reload; the seven-day overlay and generated schedule preview reflect the persisted template.
3. Invalid, overlapping or cross-day weekly intervals are rejected by both client feedback and server validation; stale/failed reads do not masquerade as an empty template.
4. An authorized operator can add/edit/remove dated absence intervals in OSK-local time and reload the exact instants.
5. Saving an absence that overlaps an existing availability slot or resource claim is rejected; no reservation, lesson, or attendance is silently changed.
6. DST spring-forward and fall-back cases are tested, including both distinct instants in a repeated local minute and ambiguous new input.
7. Unauthorized, foreign-tenant, archived-instructor and own-scope mismatch attempts fail closed; no UI-only permission assumption.
8. Browser E2E covers the whole workflow from instructor-week lane through edit, save, refresh, conflict handling and unchanged lesson claims. PostgreSQL runtime tests cover server authorization, audit, interval validation, conflict rollback and DST behavior.
9. Update screen specification, OpenAPI only if the existing API contract is actually changed (not expected), and CalendarTraining traceability.
10. Full Implementation CI and API Contract Gate must pass on the exact final head SHA before merge.

## Non-goals

No new weekly scheduling model, migration, endpoint, availability publication, waitlist policy, booking rule, automatic resource assignment, or notification delivery. This is a calendar-first operational workflow over existing audited domain commands, not a second source of truth.
