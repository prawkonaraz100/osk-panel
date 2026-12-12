# Sales CRM — lead creation date range filter

Status: implemented on a dedicated branch; merge remains gated by exact-head Implementation CI 6/6.

## Scope

Expose the existing `sales_leads.created_at` field as an inclusive calendar-date range filter in the lead register:

- `created_from`: inclusive lower bound.
- `created_to`: inclusive upper bound.
- Either bound can be used independently.
- Clearing a bound omits its query parameter.
- When both are present, the upper bound must be on or after the lower bound.
- Invalid calendar dates and reversed ranges return validation errors.

The filter uses the stored calendar date of the existing `created_at` timestamp. It is applied inside the existing organization-scoped lead query before count, pagination and sorting.

## Verification

- PostgreSQL feature coverage checks inclusive bounds, lower-only and upper-only ranges, and cross-tenant exclusion.
- Chromium verifies exact query parameters, filtered rows, clearing the range and invalid-date/reversed-range rejection.
- OpenAPI, screen specification and implementation traceability are updated.

## Boundaries

- No database or migration changes.
- No new endpoint, permission, role grant, feature flag or automatic OSK activation.
- No lead writes or lifecycle/audit changes; only the isolated E2E fixture adjusts synthetic `created_at` values for deterministic date-range assertions.
- No production/demo access or writes.
