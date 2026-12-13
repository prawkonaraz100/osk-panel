# Calendar lesson editing, rescheduling and safe copy

## Scope

This stage extends the instructor-week planner delivered in PR #334. It uses the existing versioned TrainingSession update command and the existing server-side schedule claims as the only conflict authority.

## Delivered in this PR

- Open a planned practical lesson from calendar details and enter an editor for its schedule.
- Drag a planned lesson to another instructor/day lane in the instructor-week view. The editor is prefilled with the target day, instructor and original local start time; the user explicitly confirms the change.
- Edit start/end, instructor, vehicle, location, display name and custom meeting place.
- Submit through PATCH /api/v1/training-sessions/{id} with the current If-Match ETag. The server checks authorization, tenant scope, course state, active resources and the version, then replaces resource claims transactionally. A resource conflict rolls back the update.
- Undo the most recent edit in the current editor by submitting the previous field values against the latest ETag. A stale version or conflict is surfaced; there is no blind retry.
- Copy a lesson as a new planned practical TrainingSession through POST /api/v1/calendar/driving-lessons with an idempotency key. Only the course binding, schedule, resource assignments and display/location metadata are copied. Attendance, training-hour ledger entries, completion/cancellation state, audit history and prior version are not copied.
- Search calendar events by student, instructor, vehicle, location, display name or custom meeting place; filter by lifecycle status.
- Print the currently displayed calendar with navigation, filters and controls hidden.

## Safety and invariants

- Student/course assignment is intentionally not editable in this stage. The canonical student is derived from the exact active course enrollment. Reassigning a student requires an explicit course-selection workflow and separate acceptance tests; it must not be inferred from a drag operation.
- Completed and cancelled lessons are not draggable or editable.
- The browser never treats a client-side availability preview as a reservation. The existing backend schedule-claim checks remain authoritative for student, instructor, vehicle and location.
- Update uses If-Match; copy uses an idempotency key.
- No migration, permission grant, provider integration, automatic OSK activation, production or demo operation is included.

## Remaining calendar gaps

- Waitlist/queue: no established calendar waitlist API or durable model was identified in the existing calendar routes. Do not invent a queue or connect a notification provider in this stage. Define eligibility, ordering, expiry, consent, notification channel, retention and whether offers reserve resources before implementation. Decisions about external providers/costs and consent/retention require Tomasz.
- A dedicated multi-resource availability comparison panel, robust conflict preflight messaging and broader search/filter UX remain follow-up work.
- A dedicated daily print plan is now available from the calendar header. It lists every event for the cursor day, independent of visual filters, with time, type, title, student, instructor, vehicle, location/custom place and status; output is isolated to an A4 landscape browser print / Save as PDF view. It uses the already-loaded calendar projection and does not mutate data. A server-generated PDF remains deferred.
- Drag-and-drop is an explicit proposal only: actual persistence occurs after user confirmation in the editor.

## Verification

The browser E2E in resources-calendar.spec.js covers dragging a planned lesson to another instructor-week day, versioned PATCH persistence and safe copy creation. The full Implementation CI remains the merge gate.


## Follow-up stage — dedicated daily print plan

- The calendar header opens a separate print-only day sheet for the current cursor date in Europe/Warsaw.
- The sheet includes all loaded event types regardless of active UI filters, sorted chronologically, and displays the linked student and resource details where present.
- Browser print / Save as PDF is scoped to the sheet and uses A4 landscape. The existing generic current-view print action remains separate.
- The daily sheet is a read-only projection of `/api/v1/calendar/events`; it does not reserve resources, create a new export endpoint, or change event state.
- Chromium E2E verifies completeness despite filters, ordering, resource details, print action, and absence of external provider calls.


## Follow-up — keyboard and touch alternative to drag-and-drop

The instructor-week lesson card now exposes a dedicated, keyboard-focusable “Edytuj / przesuń” action for planned lessons. Enter/Space activation follows the same versioned editor and server-side conflict validation as the pointer drag flow. The action has a 44px minimum touch target and a visible focus indicator. Drag-and-drop remains an optional pointer shortcut, not the only way to reschedule a lesson.
