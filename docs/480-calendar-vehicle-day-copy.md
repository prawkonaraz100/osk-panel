# 480. Calendar vehicle day copy

## Operator value

A dispatcher can reproduce a fleet vehicle's planned practical-lesson day on another date and assign the copied lessons to another active vehicle. This is useful when the office rotates vehicles, moves a group of bookings to a replacement car, or prepares a comparable fleet schedule without re-entering every lesson.

## Workflow

1. Select the source OSK-local date and vehicle.
2. Load only planned practical lessons whose canonical resource claims use that vehicle.
3. Select the destination OSK-local date and active vehicle.
4. Review the per-lesson server preflight. It retains the original course, student, instructor, location and elapsed duration while substituting the selected vehicle.
5. Any student, instructor, vehicle or location conflict, or expired required document, blocks confirmation. Warnings remain visible.
6. Confirm once. The existing idempotent bulk-copy command creates the complete set inside one transaction; any authoritative conflict rolls back the entire batch.

## Copy semantics and safeguards

- Only planned practical sessions are copied. Completed/cancelled events and ordinary calendar events are excluded.
- New sessions start planned at version 1. Attendance, completion, cancellation, training-hour ledger entries, lifecycle history and audit history are not copied.
- Source and destination days use the active OSK IANA timezone; the browser timezone is not authoritative.
- The preflight is advisory, not a reservation. The existing create command rechecks course, tenant/resource scope, documents and resource claims at commit time.
- Existing calendar.view, training_sessions.view and training_sessions.create authorization remains authoritative and default-deny. No grant is added.
- No migration, new endpoint, automatic reschedule, external provider, notification, production/demo deployment or OSK activation is introduced.

## Verification

PostgreSQL verifies that a copied session can change vehicle while retaining its course and instructor and claims the selected target vehicle. Chromium verifies a same-day vehicle conflict blocks all writes, then a conflict-free target day creates the complete batch with one idempotency key. Existing instructor-day copy and all other calendar tests remain intact.
