# Sales CRM — show follow-up task assignee

Status: implemented on the task branch; merge remains gated by all six required Implementation CI checks.

## Scope

Display the assigned staff member next to each follow-up task in the lead detail panel.

- Use the existing `assigned_membership_id` task field.
- Resolve the ID through the already available active-organization member projection.
- Render `Opiekun: [name]` when that projection is available.
- Use the neutral `Przypisany pracownik` fallback when the name is not available.

## Implementation and verification

- Extended the Vue task type to include the existing API field.
- Added a small display helper using the already-loaded `members` list.
- Extended Chromium E2E to verify a task assigned to Anna Testowa is rendered with her name.
- Updated the screen specification and implementation traceability.

## Boundaries

- No database or migration changes.
- No endpoint, permission, role grant, feature flag or automatic OSK activation.
- No changes to task assignment, task lifecycle, audit, concurrency or tenant filtering.
- Member-name resolution uses the existing authorized member list; it does not fetch or expose additional membership data.
- No production/demo access or writes; browser E2E uses isolated synthetic data.
