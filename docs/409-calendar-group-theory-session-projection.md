# 409. Calendar — group theory session projection

## Goal

Make planned and completed group theory sessions visible in the shared OSK calendar. The operator should not need to reconstruct instructor workload by switching between the student training profile and the calendar.

## Existing authority

- `group_training_sessions` remains the canonical source of group theory schedule and attendance.
- `group_training_sessions.view` is required in addition to the existing `calendar.view` scope.
- The projection is read-only. Creating sessions, marking attendance, completing a session and correcting attendance continue through the existing group theory workspace and commands.
- The calendar view scope is applied to the instructor and participant students. A member with only assigned-location scope does not gain access to group sessions.
- Participant identities are not copied into the calendar event payload. The projection exposes no participant list or count.
- No migration, endpoint, permission, grant, role preset, feature flag or activation change.

## Projection

- Event source: `group_training_sessions`.
- Event type: `group_theory_session`.
- The canonical group session UUID is reused as the projection identity.
- The projection includes the instructor, OSK-local start/end instants, lifecycle status and version.
- Instructor and student filters match the canonical session and its participants. Vehicle/location filters do not match because group theory sessions do not reserve those resources.
- Group theory sessions appear in the daily print plan and date-range ICS export.
- A session is never represented as a practical driving lesson and never enters practical lesson drag/drop, completion, attendance-credit or rescheduling commands.

## Acceptance

1. A member with both `calendar.view` and `group_training_sessions.view` sees group sessions in the shared calendar.
2. A member without the group view grant receives no group session projection; calendar loading continues normally.
3. Existing calendar date, instructor, student, vehicle and calendar-view scopes are respected.
4. The UI distinguishes `Sesje teorii` from practical `Jazdy`, uses the OSK timezone and does not expose participant identities.
5. The same canonical session appears in the daily PDF and ICS export.
6. Existing group attendance, correction, course-minute accounting, resource claims and tenant isolation remain unchanged.
7. PostgreSQL runtime tests, Chromium browser tests, API Contract Gate, traceability, Pint, PHPStan, frontend and all existing CI gates remain enabled. Implementation CI and API Contract Gate must both pass on the same final SHA before merge.

## Boundaries

CRM remains **NIE WYDAWAĆ** and A21 remains `BLOCKED_EXTERNAL_EVIDENCE`. No production/demo deployment, automatic OSK activation, SMS/e-mail/push, paid provider, payments, PKK/PWPW or external integrations.
