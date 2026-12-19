# Sales CRM A17 — OSK timezone correctness

**Status: IN PROGRESS · CRM NIE WYDAWAĆ**

## Current implementation baseline

The current CRM workspace has moved beyond the earlier mixed-timezone behavior:
- `SalesCrmWorkspace.vue` stores the authoritative `meta.timezone` and server `meta.as_of` returned by the lead list; it uses that IANA zone for timestamp rendering, local datetime field values and task-day grouping.
- Local `datetime-local` values are sent as wall-time strings; the API resolves them using the active organization's timezone. The browser does not submit its timezone as authority.
- `SalesContactQueue.vue` formats both queue items and the server clock with the timezone returned by the queue projection.
- `SalesLeadService::contactQueue` derives `today`, `day`, `upcoming` and `overdue` boundaries from `organizations.timezone`.
- `SalesReportService::summary` compares open task instants against the same organization's current instant and returns the timezone and `as_of`.
- Existing Chromium coverage runs a Los Angeles browser against a Warsaw OSK and verifies lead/task local-time entry and display.

## CRM regression added in this package

`SalesCrmLeadsApiCoreTest::test_contact_queue_and_sales_report_respect_23_and_25_hour_osk_days` compares exact task IDs at the inclusive start/exclusive end of Warsaw's spring-forward and fall-back days, including both instants in the repeated autumn hour. It checks `day`, `today`, `upcoming`, `overdue` and the report's overdue count against the same frozen server instant. The first exact-head CI run exposed a fall-back defect: deriving the server clock directly in the OSK timezone could misclassify the second occurrence of 02:30. The services now take one UTC clock instant as the source of truth, derive the OSK-local clock from that instant, and use UTC for SQL comparisons and local-day boundaries. Lead overdue/date filters and the sales report share that clock contract. The regression checks future lead follow-ups and requires the queue and report to return the same `as_of`. The fix is pending exact-head CI.

`A17` remains in progress until this CRM regression is green on the exact PR head and the wider calendar/ICS audit is complete.

## Acceptance scope

1. Resolve the active organization's validated IANA timezone server-side for every CRM read/write that interprets a local calendar date or datetime. Never accept a timezone supplied by the browser as authority.
2. Keep persisted instants unambiguous (UTC/offset-aware); convert OSK-local datetime input to an instant on the server. Reject invalid local times and define deterministic behavior for ambiguous DST wall times; do not silently shift them.
3. Return the authoritative timezone and a single server `as_of` instant in CRM projections used by the workspace, contact queue and tasks.
4. Render date/time values and compute today/tomorrow/overdue/next-seven-day boundaries in the OSK timezone, not the browser timezone.
5. Validate calendar-date filters as strict ISO dates and derive inclusive/exclusive boundaries in the OSK timezone, including DST 23/25-hour days.
6. Cover the full browser path with device timezone different from the OSK timezone, plus PostgreSQL/API boundaries around midnight, DST spring-forward/fall-back, ambiguous/nonexistent wall times, date filtering, overdue, task buckets and list/report consistency.
7. Preserve tenant scope, current permission checks, optimistic versioning, idempotency and audit/outbox transaction behavior.

## Non-goals and release boundary

No new communications, paid providers, SMS/e-mail/push, imports/exports, notes/attachments, new permissions or automatic grants. No schema migration unless an existing timezone field/config contract demonstrably requires it; no assumed OSK timezone defaults. No production/demo operation, OSK activation, CRM release, or PKK/PWPW change. CRM remains **NIE WYDAWAĆ**.

## Evidence

- A17 in `docs/sales-crm-release-audit.md`.
- Current implementation: `SalesLeadService::contactQueue`, `SalesReportService::summary`, `SalesCrmWorkspace.vue` and `SalesContactQueue.vue` use the active organization's IANA timezone.
- Regression: PostgreSQL queue/report DST boundary test plus Chromium with a different browser timezone; full CI and API Contract Gate remain required.

This file records the acceptance contract only. Do not mark A17 implemented until the tests prove the whole path on the same SHA.


## Contact-history projection added to the A17 acceptance set

The audit found one remaining browser-local path: ContactHistory.vue formatted and created occurred_at, follow_up_at and recorded_at with the device timezone. The A17 CRM candidate now receives the authoritative meta.timezone already loaded by SalesCrmWorkspace.vue, renders those instants in the OSK timezone with an explicit UTC offset, and resolves datetime-local wall times to UTC before calling the existing endpoint. Nonexistent spring-forward minutes and repeated fall-back minutes fail closed without a write. Seconds are preserved.

This is a candidate implementation, not closure of the complete A17 gate. The remaining calendar projections and independent operator acceptance still have to be completed. CRM remains NIE WYDAWAĆ.
