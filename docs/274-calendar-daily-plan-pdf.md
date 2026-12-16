# Calendar daily-plan PDF export

**Status: implementation in PR.** This slice adds a dedicated, read-only PDF artifact to the existing calendar day-plan workflow. CRM remains **NIE WYDAWAĆ** and A21 remains `BLOCKED_EXTERNAL_EVIDENCE`.

## Contract

- Endpoint: `GET /api/v1/calendar/day-plan.pdf?date=YYYY-MM-DD`.
- The date is a civil date in the active organization's IANA timezone. The server derives the interval from local midnight to the next local midnight, then converts both boundaries independently to UTC; DST days may span 23, 24 or 25 hours.
- Authorization reuses the current `calendar.view` membership and the exact existing organization/own/assigned visibility rules. The query accepts no tenant, timezone, resource, or scope override.
- The PDF is a read-only projection of the same calendar event sources as the calendar UI: general events, formal driving lessons, availability bookings and important-date projections.
- Every event overlapping the selected local day is included once and sorted by actual start instant, then stable source identity. The export must not truncate large days.
- Each row displays OSK-local start/end time, event type/title, status and available authorized student/instructor/vehicle/location labels. Repeated DST wall times include the UTC offset.
- Header displays organization name, selected local date, IANA timezone, generation timestamp and total row count. Tables repeat their column header on every page and page numbers are present.
- Empty days still produce a valid one-page PDF with an explicit empty-state sentence.
- PDF response uses `application/pdf`, attachment disposition, and `Cache-Control: private, no-store`.
- No lifecycle, audit, outbox, booking, notification, or other domain write occurs.

## Security and exclusions

- No new permission, role preset, automatic grant, tenant selector, persistent data, migration, scheduled job, external provider, email/SMS/push or payment.
- No use of browser-supplied timezone as authority; no cross-tenant resource lookup.
- No production/demo deployment, OSK activation, CRM release, PKK/PWPW work, or change to A21 evidence.

## Acceptance

1. PostgreSQL tests prove organization-local day boundaries, DST 23/25-hour days, tenant isolation, assigned-student/own-instructor scope and no writes.
2. PDF renderer tests prove valid PDF structure, Polish text encoding, deterministic ordering, long-day pagination, repeated table headings, page numbering and empty-day output.
3. Chromium verifies selected date, download filename/content type, PDF metadata/text and full row count for a multi-page synthetic day.
4. API contract and implementation traceability are updated.
5. Full Implementation CI and API Contract Gate pass on the same final SHA before merge.
