# Calendar role-focused views and responsive UX

## Scope

This package improves the calendar experience for office staff, instructors and students without changing canonical scheduling ownership or granting permissions.

## Planned acceptance criteria

- Office, instructor and student views expose only records already authorized by the active tenant and permission scope.
- Instructor view is anchored to the active staff-profile identity; query parameters cannot widen its scope.
- Student view is anchored to the authenticated student/course context; it cannot enumerate another student's lessons.
- Calendar requests are bounded to the visible date window and have explicit, tested limits.
- Loading, recoverable error/retry, empty, forbidden and missing-configuration states are explicit and accessible.
- Responsive mobile layout preserves essential calendar actions and information without horizontal page overflow.
- Keyboard navigation has semantic labels, predictable tab order, visible focus, and operable date/view/filter controls.
- No external notifications, paid providers, PKK/PWPW changes, deployment or automatic OSK activation.

## Required verification

- PostgreSQL feature tests for tenant and own-scope isolation, date-window boundaries, limits and forbidden access.
- Chromium E2E for office/instructor/student workflows, empty/error/loading states, keyboard use and mobile viewport.
- Backend Pint/PHPStan, frontend lint/typecheck/build, Implementation CI, API Contract Gate and traceability.
- No test or quality gate may be disabled or weakened. Merge only with every required check green.
