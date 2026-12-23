# Weekly dispatch paired-resource quick-create

## Outcome

Quick-create actions on the weekly dispatch instructor and vehicle lanes now suggest the earliest 60-minute slot where the lane's resource and an active counterpart resource visible in the current weekly resource filter are both free. The existing lesson form opens with the selected day, time, instructor and vehicle prefilled.

## Slot calculation

- Uses the current calendar event projection and the organization's IANA timezone.
- Searches 08:00–19:00 in 30-minute increments for a 60-minute lesson.
- Instructor-lane actions find a visible active vehicle; vehicle-lane actions find a visible active instructor.
- Existing scheduled, planned, booked and booked-unformalized commitments block an overlapping candidate for either resource.
- If no pair is free, the lane displays an explanatory empty state instead of offering a misleading single-resource slot.

## Authority and safety

- A suggestion is a convenience hint based on the loaded calendar projection, not a reservation or conflict guarantee.
- The operator can review and change the prefilled resources and time in the existing lesson form.
- Existing server-side validation, authorization, conflict checks, resource claims and explicit save remain authoritative.
- Opening or cancelling the form performs no write.
- No new endpoint, migration, permission, grant, persistent state or external provider is introduced.
- No automatic assignment, SMS/email/push, paid provider, production/demo release or OSK activation. CRM remains **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**.
