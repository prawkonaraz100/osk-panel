# Sales CRM — sales report by driving category

## Scope

Extend the existing `GET /api/v1/sales/report` snapshot with `by_category`, grouping the current organization's non-archived leads by the existing requested driving category. The report includes a separate unclassified group for leads without a requested category.

The existing `driving_categories` dictionary supplies category code and label. The aggregation starts from the already tenant-scoped `sales_leads` query, so the category join cannot broaden the organization scope.

## User value

The OSK office can see the distribution of enquiries across driving licence categories (for example B and C) alongside the existing status, source and assignee breakdowns. It can also see how many enquiries have not yet been classified.

## Verification

- PostgreSQL feature test covers classified and unclassified groups and proves that a second organization's lead is excluded from the current organization's breakdown.
- Chromium verifies the B and C breakdowns in the existing synthetic Sales CRM journey.
- OpenAPI and screen/implementation traceability describe the new response field and display.

## Boundaries

- No migration or database schema change.
- No new endpoint, permission, role grant or feature flag.
- Existing report authorization remains unchanged.
- No production/demo access or writes; no OSK feature activation.
