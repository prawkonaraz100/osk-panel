# Calendar role-focused views and responsive UX

## Scope

This package improves the calendar experience for office staff, instructors and students without changing canonical scheduling ownership or granting permissions.

## Implemented acceptance criteria

- Office, instructor and student views expose only records already authorized by the active tenant and permission scope.
- Instructor view is anchored to the active staff-profile identity; query parameters cannot widen its scope.
- Student view is anchored to the authenticated student/course context; it cannot enumerate another student's lessons.
- Calendar requests from the workspace use the visible date window; API rejects incomplete ranges and ranges over 93 days while retaining compatibility for existing unbounded internal callers.
- Loading and empty states are explicit and announced; reference-data failures expose a retry action; event-load races cannot overwrite newer navigation results.
- Responsive mobile view controls and navigation have touch-sized targets and avoid page-level horizontal overflow; internal week/instructor boards may scroll horizontally by design.
- View controls expose group semantics and aria-pressed state, remain keyboard-operable, and interactive controls expose visible focus outlines.
- No external notifications, paid providers, PKK/PWPW changes, deployment or automatic OSK activation.

## Required verification

- PostgreSQL feature tests for tenant and own-scope isolation, date-window boundaries, limits and forbidden access.
- Chromium E2E for office/instructor/student workflows, empty/error/loading states, keyboard use and mobile viewport.
- Backend Pint/PHPStan, frontend lint/typecheck/build, Implementation CI, API Contract Gate and traceability.
- No test or quality gate may be disabled or weakened. Merge only with every required check green.

## Implementation notes

- `CalendarEventController::list` requires `from` and `to` together whenever a date filter is used and caps an explicit range at 93 days.
- `CalendarWorkspace.vue` ignores stale event responses after rapid navigation, exposes retry for partial reference-data failures, and announces loading/empty states.
- Chromium coverage exercises empty state, mobile viewport, and keyboard activation of view controls.
- PostgreSQL feature coverage verifies paired date bounds and the 93-day cap.
