# Sales CRM — follow-up window filter

Status: implemented on the task branch; merge remains gated by the full six-check Implementation CI.

## Scope

Expose the existing `overdue` boolean list parameter as a three-state filter:

- All follow-ups: omit the parameter.
- Overdue: `overdue=true`, with a non-null `next_follow_up_at` earlier than the current time.
- Upcoming: `overdue=false`, with a non-null `next_follow_up_at` at or after the current time.

Leads without a scheduled follow-up remain visible only in the all-results view.

## Implementation

- Replaced the one-way overdue checkbox with a labelled select control.
- Reused the existing tenant-scoped list endpoint and query implementation; no backend runtime or database change was necessary.
- Documented the exact boolean semantics in the API and screen specifications.
- Added a PostgreSQL-backed service test covering past, future, missing and cross-tenant follow-up dates.
- Added Chromium E2E assertions for all three UI states and query parameters.

## Boundaries

- No database or migration changes.
- No new endpoint, permission, role grant, feature flag, or automatic OSK activation.
- No lead writes or changes to task/lifecycle/audit state.
- Existing tenant scope and authorization remain unchanged.
- No production or demo access or writes; tests use synthetic isolated data.
