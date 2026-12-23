# Daily dispatch paired-resource quick-create

## Gap confirmed on main after PR #561

The daily dispatch board still called `instructorStartTime` / `openInstructorLesson` and `vehicleStartTime` / `openVehicleLesson`. Those helpers checked only the selected lane resource and opened the lesson form without a counterpart resource. Weekly dispatch and mobile day agendas already had paired-resource suggestions, but the daily dispatch board did not. A suggested time could therefore be occupied by the other required resource.

## Behavior

- Instructor lane quick-create finds the earliest 60-minute interval where that instructor and one active vehicle in the current daily-dispatch filter are both free.
- Vehicle lane quick-create finds the earliest 60-minute interval where that vehicle and one active instructor in the current daily-dispatch filter are both free.
- Reuses the existing organization-timezone date handling, loaded calendar event projection, paired-resource overlap check, 08:00–19:00 search window and 30-minute increments.
- The existing lesson form opens with the OSK-local date, suggested time and both resource IDs prefilled.
- When no visible counterpart has a common free interval, an empty resource lane explains that no common instructor/vehicle time exists.

## Authority and safety

- Suggestions are hints, not reservations or conflict guarantees.
- Existing server authorization, resource preflight, conflict validation, claims and explicit save remain authoritative.
- Opening or cancelling the form performs no write.
- No new endpoint, migration, permission, grant or persistence is introduced.
- No automatic assignment, external provider calls, SMS/email/push, paid provider, production/demo release or OSK activation.
- CRM remains **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**.
