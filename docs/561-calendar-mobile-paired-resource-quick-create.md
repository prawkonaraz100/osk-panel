# Mobile day paired-resource quick-create

## Gap confirmed on main

After PR #560, the weekly dispatch instructor and vehicle lanes find a common free hour and prefill both resources. The mobile instructor and vehicle day agendas still used the older single-resource helpers: instructor quick-create checked only the selected instructor, while vehicle quick-create checked only the selected vehicle. The existing screen specification also described only a selected resource ID and did not require a free counterpart. This could open a lesson form with a time that is already occupied by the other required resource.

## Behavior

- Mobile instructor-day quick-create searches for the earliest common 60-minute interval for the selected instructor and one visible active vehicle.
- Mobile vehicle-day quick-create searches for the earliest common 60-minute interval for the selected vehicle and one visible active instructor.
- Both directions use the existing loaded calendar projection, organization timezone, 08:00–19:00 search window, 30-minute increments and the same blocking statuses as weekly dispatch.
- The existing lesson form opens with OSK-local date, suggested time and both resource IDs prefilled.
- If no visible counterpart has a common free interval, the action is disabled and explains that no common free time exists.
- Counterpart selection is restricted to the active resources visible in the current mobile resource filters.

## Authority and safety

- Suggestions are hints, not reservations or conflict guarantees.
- Existing server authorization, resource preflight, conflict validation, claims and explicit save remain authoritative.
- Opening or cancelling the form performs no write.
- No new endpoint, migration, permission, grant or persistent state is introduced.
- No external provider calls, automatic assignment, SMS/email/push, paid provider, production/demo release or OSK activation.
- CRM remains **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**.
