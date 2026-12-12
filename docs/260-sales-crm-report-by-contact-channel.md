# Sales CRM — report by preferred contact channel

## Scope

Extend the existing `GET /api/v1/sales/report` snapshot with `by_contact_channel`, grouping the current organization's non-archived leads by the existing `preferred_contact_channel` field.

Known values are displayed as Polish labels:
- `phone` → Telefon
- `email` → E-mail
- `sms` → SMS

Leads without a selected preference remain visible in a separate `Nie podano` group. Unknown stored values are retained and displayed as their raw value rather than silently discarded.

## User value

The OSK office can see how prospective learners prefer to be contacted, including how many enquiries have not stated a preference. This is a reporting projection only; it does not initiate calls, email or SMS.

## Verification

- PostgreSQL feature test covers selected and unselected values and proves that a second organization's lead is excluded from the current organization's breakdown.
- Chromium verifies the Polish E-mail and Nie podano labels in the existing synthetic Sales CRM journey.
- OpenAPI, screen specification and implementation traceability are updated.

## Boundaries

- No migration or database schema change.
- No new endpoint, permission, role grant or feature flag.
- Existing report authorization and tenant predicate remain unchanged.
- No outbound communication or marketing action is triggered.
- No production/demo access or writes; no OSK feature activation.
