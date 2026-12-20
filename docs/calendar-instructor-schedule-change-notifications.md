# Instructor in-app schedule-change notifications

## Product decision

Office-managed changes to an already planned **practical driving lesson** can create an in-app notification for the affected instructor. This is a convenience projection over the existing TrainingSession audit event; it does not create a new scheduling or communication channel.

The notification is emitted only for:
- a changed start/end/duration;
- an instructor reassignment or removal;
- a vehicle or location change;
- cancellation of a planned practical lesson.

Theory sessions, lesson creation, attendance, completion, display-name/custom-meeting-place-only edits and learner-booking formalization do not use this projector. Learner booking keeps its existing notification flow, so booking confirmations are not duplicated.

## Recipient and payload rules

- The active staff-membership link for the previous instructor receives the removal/reassignment/cancellation notice.
- The active staff-membership link for the new instructor receives the assignment/reassignment notice.
- A same-instructor schedule/resource change produces one notice.
- Missing, archived, unlinked or inactive staff/membership/user records are not recipients.
- Every notification references the exact organization-scoped `domain_events` row created by the same business transaction.
- The payload is limited to a Polish message, training-session ID, start/end instants and change kind. It does not contain student IDs, course IDs, cancellation reasons, notes or other student data.
- The notification insert is transactional with the schedule mutation and audit/outbox event. A duplicate source-event/recipient pair is ignored.

## Activation and communication boundary

- Global kill switch: `CALENDAR_SCHEDULE_NOTIFICATIONS_ENABLED`, default `false`.
- Membership preference: `instructor_notifications.schedule_changed`, default `false` for existing and new memberships.
- The preference update accepts the new field optionally, preserving its current value for older clients that still send the original three fields.
- The dashboard notification center hides this notification type while the global switch is off.
- Delivery is **in-app only**. No SMS, e-mail, push, paid provider, external dispatch or automatic OSK activation is introduced.

## Implementation and evidence

- `CalendarScheduleNotificationProjector` validates the exact organization event and projects notifications inside the existing TrainingSession transaction.
- Office update/cancel endpoints and bulk assignment/reschedule services explicitly opt into the projector. Other callers retain the default-off method argument, keeping learner-booking formalization separate.
- `InstructorNotificationPreferences`, `ActivityNotificationController` and `SettingsWorkspace.vue` expose the explicit per-membership preference.
- `ActivityNotificationService` applies the global kill switch to list/read visibility.
- Regression coverage: `tests/Feature/CalendarScheduleNotificationCoreTest.php`, `tests/Feature/DashboardNotificationCoreTest.php` and `tests/Unit/DashboardUiContractTest.php`.
