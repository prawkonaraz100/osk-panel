# Sales CRM — lead list sorting slice

Status: implemented on the task branch; merge remains gated by the full six-check Implementation CI.

## Scope

Expose the existing server-side lead-list sort contract in the CRM workspace. The operator can sort by creation time, last update, next follow-up, pipeline status, or surname, in ascending or descending order. The server remains authoritative: the UI sends only the selected sort key and direction, and `SalesLeadService::list` applies its existing whitelist and stable `id` tie-breaker.

## Reverse-engineering traceability

- `specs/screens/sales-crm-leads.yml`: list sorting whitelist and stable tie-breaker — implemented in the list controls.
- `docs/sales-crm-leads-design.md`: tenant-scoped lead register, stable pagination, and whitelisted sort — preserved; no new API operation.
- `docs/96-reverse-engineering-preservation-contract.md`: search, filters, and sorting are first-class list capabilities — this slice closes the UI gap for the already-materialized sort API.
- Confidence: `OWN_PRODUCT_DECISION` for the Sales CRM screen specification.

## Changes

- Added labeled sort-field and direction controls to the lead list search form.
- Added the existing `sort` and `direction` query parameters to list requests.
- Added Chromium assertions for ascending and descending surname order and verified the outgoing request parameters.

## Boundaries

- No database or migration changes.
- No API route, payload schema, permission, role-template, or feature-activation changes.
- Read-only list query only; no new audit event is appropriate.
- No production or demo access or writes; browser coverage uses synthetic isolated test data.
