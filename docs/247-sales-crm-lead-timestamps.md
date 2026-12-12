# Sales CRM — lead record timestamps

Status: implemented on the dedicated branch; merge is not authorized until exact-head CI is green and the owner reviews the PR.

## Scope

Show two useful record timestamps in the existing lead detail:

- **Dodano do CRM** — when the enquiry record was created.
- **Ostatnia zmiana** — when the lead record was last updated.

Both values come from the existing tenant-scoped lead projection fields `created_at` and `updated_at`. They use the existing Polish medium-date / short-time formatter.

## Validation

- Chromium verifies the creation and update timestamps displayed by the detail against the values returned by the existing API.
- No new endpoint or data source is introduced.

## Boundaries

- No database or migration changes.
- No new permission, role grant, feature flag or automatic OSK activation.
- No production/demo access or writes.
- No changes to the lead lifecycle, audit history, or timestamp semantics.
