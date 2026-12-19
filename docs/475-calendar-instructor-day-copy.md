# Calendar instructor day copy

## Operator workflow

The calendar header exposes **Kopiuj dzień instruktora**. The operator chooses a source OSK-local date and instructor, loads that instructor's planned practical lessons, then chooses a destination OSK-local date and instructor.

The panel keeps each lesson's local start time and elapsed duration. The course, student (through the exact course enrollment), vehicle, location and optional meeting metadata remain linked. Completed and cancelled sessions are never copied.

## Preview and final write

Before enabling confirmation, the UI calls the existing server-side driving-lesson preflight for every target lesson. The preview identifies student, instructor, vehicle and location overlaps, required expired-document blockers, and non-blocking document warnings. Any conflict or blocker prevents confirmation. The preview is advisory and does not reserve a resource.

Confirmation sends one idempotent request to `POST /api/v1/calendar/driving-lessons/bulk-copy`. The backend delegates each new lesson to the canonical `TrainingSessionService::create` command inside one outer database transaction. The canonical command rechecks active course, tenant/resource scope, required documents and PostgreSQL resource claims. If any item fails, the transaction rolls back every new lesson. No partial day is left behind.

The endpoint requires the existing `training_sessions.create` permission. Source projections retain the existing calendar and training-session view scopes. No permission is granted by this feature and no scope is widened.

## Copy semantics

Every new lesson starts as `planned` at version 1. Only course enrollment, target interval, chosen instructor, vehicle, location, display name and custom meeting place are copied. Attendance, completed/cancelled state, training-hour ledger entries, lifecycle history and audit history are not copied. The new creation events are audited as new TrainingSessions.

## Limits and safety

- One batch contains 1–50 planned practical lessons.
- All source and destination dates are interpreted in the active OSK timezone; browser timezone is not authoritative.
- The preflight is not a reservation. The final transaction rechecks every rule to close the race between preview and confirmation.
- An idempotency key protects the final batch request.
- No SMS, email, push, paid provider, schema migration, automatic OSK activation, production or demo operation is included.
- CRM remains **NIE WYDAWAĆ**.

## Verification

- Feature tests cover atomic rollback when a later item conflicts and default-deny without `training_sessions.create`.
- Chromium E2E covers a conflict-blocked preview with zero writes, then a successful complete day copy with new planned sessions.
- Implementation CI and API Contract Gate remain mandatory on the same final commit SHA.
