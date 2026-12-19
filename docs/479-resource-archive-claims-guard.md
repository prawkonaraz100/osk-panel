# 479. Resource archive requires a resolved calendar

## Product gap

The staff and vehicle screens already exposed a read-only preview of future and ongoing calendar claims. The preview then allowed archiving anyway, leaving future schedule entries attached to a resource that the office had retired. The screen specifications explicitly left future-event resolution as an open own-product decision.

## Decision

An instructor or vehicle cannot be archived while any calendar resource claim for that resource has `ends_at > now` in the same organization. This includes ongoing and future claims across formal lessons, group sessions, availability bookings and ordinary calendar events.

The operator must reschedule or cancel those claims through the existing calendar workflows. Archive never changes calendar claims itself.

## Enforcement

- The archive domain service checks the claim boundary inside its existing transaction, after locking the organization and resource.
- Staff archive performs the check before unlinking staff membership, suspending access or clearing bound sessions.
- Vehicle archive performs the check before changing archive state.
- A remaining claim returns the existing resource conflict (HTTP 409) with an actionable message.
- The UI uses the existing impact preview, blocks the confirmation while claims remain, and only offers archive when the preview is clear.
- The check is tenant-scoped and does not expose student identity.

## Acceptance

- PostgreSQL tests prove staff and vehicle archives fail closed with no partial membership, resource or schedule mutation.
- Chromium proves both screens show the blocker and keep the resource active while a future calendar claim exists.
- Existing no-claim archive and restore lifecycle tests remain unchanged.
- No migration, endpoint, permission, grant, automatic reschedule/cancel, provider, notification or deployment is introduced.
