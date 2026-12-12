# Sales CRM — one-click lead filter reset

## Scope

Add a one-click action to clear the current lead search and filter criteria in the existing Vue workspace.

Cleared values: free-text search, status, assigned member, enquiry source, requested driving category, preferred contact channel, created-from/to dates and follow-up window. The list returns to page 1. Sort field and direction are intentionally preserved.

## Implementation and verification

- UI-only change in the existing Sales CRM workspace.
- Uses the existing GET /api/v1/sales/leads request; no new API contract.
- Chromium acceptance coverage applies all filter types together, verifies the empty result, activates the reset action, checks omitted filter query parameters, verifies the original results return and confirms sort order is preserved.
- Screen specification and implementation traceability are updated.

## Boundaries

- No database or migration changes.
- No new endpoint, permission, role grant or feature flag.
- No lead/student data mutation, outbound communication or automatic workflow.
- No production/demo access or writes; no OSK feature activation.
