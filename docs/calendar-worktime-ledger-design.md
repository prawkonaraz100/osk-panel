# Operational staff work-time ledger

## Product boundary

This slice promotes the previously deferred employee work-time tracking capability into the calendar workstream. It is an **operational record of completed work intervals**, not payroll software.

The ledger records only:
- staff profile;
- start and end instants;
- total break minutes;
- record status (recorded or voided);
- optimistic version and audit provenance.

An interval is entered after it has ended. Future/planned shifts are not work-time records. The interval is limited to 24 hours, break minutes cannot exceed elapsed minutes, and active entries for one staff profile cannot overlap. Entries may overlap driving lessons because a work-time interval represents the instructor's working period and includes those lessons; it is not a second calendar reservation.

## Access and activation

- Existing permissions only: `worktime.view.own`, `worktime.view.organization`, `worktime.manage`.
- No new permission codes and no role-template changes or automatic grants.
- Instructors/lecturers with `worktime.view.own` see only the staff profile linked to their active membership.
- HR/authorized staff with `worktime.view.organization` can see organization records; `worktime.manage` is required for create, correction and void.
- Global kill switch `CALENDAR_WORKTIME_ENABLED` defaults to `false`.
- Per-OSK setting `calendar_worktime.enabled` defaults to `false` and is owner/admin managed.
- Effective access requires both switches and the relevant existing permission. Existing role templates do not activate the feature while either switch is off.

## Data integrity and audit

- `work_time_entries` is tenant-scoped with composite foreign keys to staff profiles and organization memberships.
- PostgreSQL enforces positive intervals, maximum 24-hour duration, valid break minutes, and no overlapping non-voided intervals for the same staff profile.
- Corrections increment `version` and use If-Match optimistic concurrency.
- Voiding is terminal; no hard delete or reopen.
- Create/update/void each write an organization-scoped `AtomicAuditOutbox` event in the same transaction.
- Audit payloads contain changed field names and state only; no free-text note or student/course data is stored.
- Work-time history is operational and append-only through the existing audit log.

## Explicit non-goals

No payroll, wages, overtime calculation, statutory working-time compliance, payslips, payroll export, external provider, clock-in/out, geolocation, device monitoring, automatic tracking, SMS, e-mail or push. No automatic activation for any OSK. No production/demo changes.

## UI

A dedicated **Czas pracy** view is added to the calendar workspace:
- own-only users see their linked staff profile;
- organization viewers can filter by staff and date range;
- weekly totals show elapsed time, breaks and net recorded time as operational summaries only;
- authorized managers can add, correct and void records;
- voided records remain visible in history with their audit trail.

## Controlled migration

The new table is a Stage-5 extension with explicit preflight, expand and validate phases, a registered plan/implementation manifest, shared PostgreSQL advisory lock, execution journal, exact Git blob identities and manual-review restart classification. It is not discoverable through the ordinary Laravel migration path.
