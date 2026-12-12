# Sales CRM — show lead assignee in details

Status: implemented on the lead-assignee-label branch; merge remains gated by all six required Implementation CI checks.

## Scope

Show the assigned staff member in the lead detail summary.

- Use the existing `assigned_membership_id` from the lead detail response.
- Resolve the ID through the already-loaded active-organization member projection.
- Render `Opiekun: [name]` when available.
- Use `Przypisany pracownik` as a neutral fallback when the authorized member list does not contain the name.
- Do not display an assignee row when the lead has no assigned membership.

## Verification

- Extended the existing Chromium golden path to assign a lead to Anna Testowa and assert the name appears in the lead details.
- Updated the screen specification and implementation traceability.

## Boundaries

- No database or migration changes.
- No endpoint, permission, role grant or feature flag.
- No changes to assignment commands, audit, tenant scope or membership authorization.
- Name lookup uses the existing authorized member projection; no additional membership data is requested or exposed.
- No production/demo access or writes; browser E2E uses isolated synthetic data.
