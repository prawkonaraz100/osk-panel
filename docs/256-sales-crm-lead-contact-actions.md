# Sales CRM — direct contact actions from lead details

Status: implemented on the click-to-contact branch; merge is explicitly not authorized by the current task.

## Scope

Make the contact details already shown on a lead directly actionable:

- A phone number links to the `tel:` protocol.
- Phone formatting characters are removed from the URI; a leading international `+` is preserved.
- An email address links to the `mailto:` protocol.
- Both links retain the original human-readable contact value and have explicit Polish accessible names.
- Links remain in the current page; no popup or new window is opened.
- A phone link is omitted when the phone value contains no digits. An email link is shown only when an email value exists.

## Verification

- Extend the existing Chromium lead-creation golden path with a synthetic email address.
- Assert the exact `tel:+48500123456` and `mailto:maria.crm@example.test` destinations.
- Update the lead screen specification and implementation traceability.

## Boundaries

- No database or migration changes.
- No new endpoint, permission, role grant, feature flag or automatic OSK activation.
- No outbound communication is sent; clicking uses the user's local phone or mail application.
- Existing tenant-scoped lead detail data is the only source.
- No production/demo access or writes; browser E2E uses isolated synthetic data.
