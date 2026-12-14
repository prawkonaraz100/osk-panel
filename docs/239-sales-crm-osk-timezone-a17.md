# Sales CRM A17 — OSK timezone correctness

**Status: IN PROGRESS · CRM NIE WYDAWAĆ**

## Confirmed repository gap

The release audit A17 requires the OSK IANA timezone to be authoritative for all CRM date/time entry, display, filtering, sorting and task grouping, independent of the operator's device timezone. Current code is mixed:
- `SalesLeadService::contactQueue` already reads `organizations.timezone` and uses it for queue day boundaries and `as_of`.
- `SalesCrmWorkspace.vue` converts `datetime-local` fields and task deadlines through the browser's local timezone (`Date`/UTC conversion), and formats timestamps without an explicit timezone.
- Task "today / tomorrow / next 7 days" buckets use the browser's local midnight.
- Lead overdue filters use the database/application `now()` path rather than a single OSK-timezone clock contract.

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
- Current mixed behavior: `SalesLeadService::contactQueue`, `SalesLeadService::list`, `SalesCrmWorkspace.vue`, `SalesContactQueue.vue`.
- Required tests: PostgreSQL runtime, browser E2E with an intentionally different browser timezone, API contract/traceability, and existing full CI gates.

This file records the acceptance contract only. Do not mark A17 implemented until the tests prove the whole path on the same SHA.
