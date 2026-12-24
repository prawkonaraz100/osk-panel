# 605. A17 — organization-local financial reports and finance reminders

## Confirmed gap on main 00eb4e7

The A17 evidence audit in `docs/551-a17-organization-timezone-evidence-audit.md` explicitly leaves financial/CRM reports and scheduled reminders for a separate source review. The review found two concrete defects:

- `OrganizationFinancialReportService` hard-coded `Europe/Warsaw` for payment date filtering, monthly grouping and returned period metadata, even though the report is organization-scoped.
- `FinanceReminderService` calculated one Warsaw-local `today` and three-day horizon for all organizations processed by the scheduler.

The CRM sales report already uses the active organization's IANA timezone. The visible-page CRM CSV export serializes timestamp fields as received from the authorized list projection and does not derive local calendar buckets. Learner booking reminders use an elapsed 24-hour instant window, not a local calendar-date boundary.

## Complete implementation scope

- Financial report payment filtering and monthly grouping use the active organization's validated `organizations.timezone`.
- Both financial report endpoints return that same timezone in period metadata.
- Finance reminder scheduler derives `today` and the inclusive three-local-day horizon independently for each active organization from one UTC clock instant converted to that organization's timezone.
- Existing opt-in settings, tenant boundaries, recipient permissions, deduplication, event identity and notification read behavior remain unchanged.
- PostgreSQL regressions cover a payment instant that falls on different civil dates in Warsaw and Los Angeles, and reminder dates around a UTC/local-midnight boundary.

## Acceptance

- A receipt at `2027-01-01T00:30:00Z` belongs to 2026-12-31 in `America/Los_Angeles`; a receipt at `2027-01-01T08:30:00Z` belongs to 2027-01-01.
- At `2026-12-11T01:00:00Z`, an `America/Los_Angeles` OSK is still on 2026-12-10. Its 2026-12-10 charge is due today, not overdue; the reminder horizon ends on local 2026-12-13.
- Existing Europe/Warsaw behavior remains covered by the current regression tests.
- No new endpoint, table, migration, permission, grant, role, provider, communication channel or activation behavior is introduced.

## Boundaries and status

CRM remains **NIE WYDAWAĆ**. No production/demo operation or OSK activation. No SMS/e-mail/push, payment execution, paid provider or PKK/PWPW change. A17 remains **OPEN** until the remaining complete timezone inventory and independent signed OSK operator acceptance are available. A21 remains **BLOCKED_EXTERNAL_EVIDENCE**.
