# Sales CRM — filter lead list by assigned owner

Status: implemented on the task branch; merge remains gated by the full six-check Implementation CI.

## Scope

Expose the existing `assigned_membership_id` lead-list filter to users who already hold `sales_leads.assign`. The selector is populated from the existing active-organization membership projection. Selecting an owner adds the existing query parameter; clearing the selection removes it and restores all leads.

## Reverse-engineering traceability

- `specs/screens/sales-crm-leads.yml`: `list.filters.assigned_membership_id` — implemented as the "Przypisany opiekun" selector.
- `docs/sales-crm-leads-design.md`: assigned responsible staff member and assigned-membership list filter — existing domain and API reused.
- `docs/96-reverse-engineering-preservation-contract.md`: concrete list filters remain required capabilities.
- Confidence: `OWN_PRODUCT_DECISION` for the Sales CRM screen specification.

## Changes

- Added an owner filter to the lead list search form, visible only with the existing `sales_leads.assign` permission.
- Reused the existing `GET /api/v1/sales/members` projection and `assigned_membership_id` list query parameter.
- Added Chromium coverage for selecting an owner, verifying the query, seeing only that owner's lead, clearing the filter, and restoring the full list.

## Boundaries

- No database or migration changes.
- No new API route, permission, role-template, or automatic feature activation.
- Existing tenant scoping in the membership projection and lead list query remains authoritative.
- Read-only list query only; no new audit event.
- No production or demo access or writes; browser coverage uses synthetic isolated test data.
