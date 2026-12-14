# Calendar role-focused views and responsive UX

## Scope

This consolidated package improves the calendar experience for office staff, instructors and students without changing canonical scheduling ownership, tenant boundaries or permission grants.

## Implemented acceptance criteria

- Office, instructor and student views expose only records already authorized by the active tenant and permission scope.
- Instructor view is anchored to the active staff-profile identity; query parameters cannot widen its scope.
- Student view is anchored to the authenticated student/course context; it cannot enumerate another student's lessons.
- Student week requests cover the complete Monday-to-Sunday seven-day interval.
- Calendar requests from the workspace use the visible date window; API rejects incomplete ranges and ranges over 93 days while retaining compatibility for existing unbounded internal callers.
- Loading and empty states are explicit and announced; event and reference-data failures expose retry actions.
- Event-load races cannot overwrite newer navigation results.
- Month and week rendering groups filtered events by date once instead of repeatedly scanning the full event list for each cell.
- Mobile month view presents a readable agenda of days with entries instead of compressing a seven-column grid into a narrow viewport.
- Calendar period navigation supports Alt+Left / Alt+Right when focus is on the calendar surface; Escape dismisses the active calendar overlay.
- Responsive controls have touch-sized targets, visible focus states, semantic labels and no page-level horizontal overflow; internal week/instructor boards may scroll horizontally by design.
- No external notifications, paid providers, PKK/PWPW changes, deployment or automatic OSK activation.

## Required verification

- PostgreSQL feature tests for tenant and own-scope isolation, date-window boundaries, limits and forbidden access.
- Chromium E2E for office/instructor/student workflows, empty/error/loading states, mobile agenda, keyboard navigation and retry after API failure.
- Backend Pint/PHPStan, frontend lint/typecheck/build, Implementation CI, API Contract Gate and traceability.
- No test or quality gate may be disabled or weakened. Merge only with every required check green.

## Implementation notes

- `CalendarEventController::list` requires `from` and `to` together whenever a date filter is used and caps an explicit range at 93 days.
- `CalendarWorkspace.vue` ignores stale event responses after rapid navigation, exposes retry for partial reference-data failures, and announces loading/empty states.
- The mobile agenda reuses the same authorized event projection and date window as the desktop month grid.
- Keyboard shortcuts are scoped to the calendar surface and do not intercept typing in inputs, selects, textareas, buttons or dialogs.
- PostgreSQL feature coverage verifies paired date bounds and the 93-day cap; Chromium coverage verifies role controls, mobile agenda, keyboard navigation and retry.
