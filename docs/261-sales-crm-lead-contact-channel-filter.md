# Sales CRM — filter leads by preferred contact channel

## Scope

Add a filter to the existing tenant-scoped lead register for the already captured `sales_leads.preferred_contact_channel` value.

- `phone` — Telefon
- `email` — E-mail
- `sms` — SMS
- empty selection — all channels (query parameter omitted)

The API rejects unsupported filter values with HTTP 422. Filtering uses exact matches and the existing active-organization, non-archived lead query.

## Verification

- PostgreSQL feature test covers all three supported values, all-leads behavior and cross-tenant exclusion.
- Chromium verifies the email and SMS query parameters and result sets, clearing the filter, and HTTP 422 for an unsupported value.
- OpenAPI, screen specification and implementation traceability are updated.

## Boundaries

- No migration or database schema change.
- No new endpoint, permission, role grant or feature flag.
- No outbound communication, marketing consent or automatic follow-up.
- No production/demo access or writes; no OSK feature activation.
