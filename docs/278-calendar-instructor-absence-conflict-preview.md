# Calendar instructor absence conflict preview

## Problem

The instructor absence editor allowed operators to enter a period and save it, but a conflicting existing booking or calendar claim produced only a generic validation error. The operator then had to leave the editor and search the schedule manually.

## Delivered

- The existing tenant-scoped instructor absence read endpoint supports an explicit read-only preview mode: `GET /api/v1/instructors/{instructorId}/absences?preview=1&from=...&to=...`.
- The preview returns overlapping instructor claims (formal driving lessons, calendar events, group sessions and learner bookings) and published available slots that prevent an absence from being saved.
- The response is capped at 100 entries and explicitly reports truncation. The requested interval must be positive and no longer than 90 days.
- The absence editor exposes “Sprawdź kolizje” for each draft interval and shows local times in the organization timezone, conflict category and time only; student identity is deliberately not exposed by this availability-scoped preview.
- Existing absence GET/PUT behavior is unchanged when preview mode is not requested.
- Preview is read-only: it does not cancel, move, reserve, publish or mutate any schedule item. Operators must resolve conflicts manually through existing calendar workflows before saving the absence.

## Safety

- Authorization and tenant scope are rechecked by the existing availability scope authorizer.
- The preview is advisory and may become stale; the existing transactional absence write and schedule claim locks remain authoritative.
- No automatic rescheduling, cancellation, notifications, new permissions, migrations, external providers, production/demo operations or OSK activation are included.

## Verification

- Feature coverage creates an instructor-bound calendar event, checks that the preview reports it, verifies that no claims are changed, and exercises the HTTP preview endpoint.
- Existing absence save, conflict rejection, locking, tenant and scheduling tests remain unchanged.
