# Sales CRM — requested driving category capture and filter

Status: implemented on a dedicated branch; merge remains gated by exact-head Implementation CI 6/6 and API Contract Gate.

## Scope

Use the existing `sales_leads.requested_category_id` field and the existing `GET /api/v1/driving-categories` reference dictionary to:

- capture a requested driving category when creating a lead;
- preserve and edit the category when editing a lead;
- show the selected category in lead details;
- filter the lead register by an exact category ID;
- clear the filter to return to the unfiltered lead list.

Only active driving categories are offered by the existing dictionary. Unknown or malformed category filter IDs are rejected by request validation. The filter is applied inside the existing organization-scoped lead query before count, pagination and sorting.

## Verification

- PostgreSQL feature coverage verifies category capture, category updates, exact filtering and cross-tenant exclusion.
- Chromium verifies category dictionary loading, create/edit form state, detail display, filter query parameters, clearing and invalid UUID rejection.
- OpenAPI, screen specification and implementation traceability are updated.

## Boundaries

- No database or migration changes; the existing `requested_category_id` column and foreign key are reused.
- No new endpoint, permission, role grant, feature flag or automatic OSK activation.
- No production/demo access or writes.
- No lead conversion, lifecycle, assignment, audit policy or consent behavior changes.
