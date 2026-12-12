# Sales CRM — filter leads by enquiry source

Status: implemented on the task branch; merge remains gated by the full six-check Implementation CI.

## Scope

Expose a free-text source filter in the lead register using the existing `sales_leads.source_code` field. Matching is case-insensitive exact matching after trimming whitespace. The input is limited to 40 characters, consistent with the stored field. Clearing the filter omits the query parameter.

## Reverse-engineering traceability

- `specs/screens/sales-crm-leads.yml`: lead field `source_code` and the list filter set — source is now an explicit filter.
- `docs/sales-crm-leads-design.md`: enquiry source is a captured lead field; the list remains tenant-scoped.
- `docs/96-reverse-engineering-preservation-contract.md`: concrete list filters and their options must be preserved and implemented.
- Confidence: `OWN_PRODUCT_DECISION` for exposing a filter over the existing source field.

## Changes

- Added the "Filtruj według źródła" input to the Sales CRM list.
- Reused the existing `GET /api/v1/sales/leads?source_code=...` route; no new endpoint.
- Added case-insensitive exact filtering in the existing tenant-scoped lead query.
- Added request validation and documented the query parameter in the API contract.
- Added a PostgreSQL-backed service test covering case-insensitive matching and tenant isolation.
- Added Chromium coverage for the outgoing query, filtered list result, and clearing the filter.

## Boundaries

- No database or migration changes.
- No new permissions, role grants, feature flags, or automatic OSK activation.
- No writes, lifecycle changes, audit events, or ownership changes; this is a read-only list filter.
- No production or demo access or writes; tests use synthetic isolated data.
