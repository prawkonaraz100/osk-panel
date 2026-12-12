# Sales CRM — readable follow-up task statuses

Status: implemented on the task branch; merge remains gated by all six required Implementation CI checks.

## Scope

Render the existing follow-up task status values with Polish operator-facing labels:

- `open` → **Otwarte**
- `completed` → **Wykonane**
- `cancelled` → **Anulowane**

Unknown future values fall back to their raw value so the UI does not hide an unexpected state.

## Implementation and verification

- Added a presentation-only status-label map in the Vue workspace.
- Kept the API contract, stored status values, task lifecycle commands, concurrency/version checks, audit and permissions unchanged.
- Extended Chromium E2E to create, complete and cancel follow-up tasks and verify each rendered label.

## Explicit boundaries

- No database or migration changes.
- No endpoint, permission, role grant, feature flag or automatic OSK activation.
- No changes to task due-date storage or rendering. The screen contract specifies the organization IANA timezone, but this workspace does not currently receive that timezone; raw timestamp rendering is intentionally left unchanged until that source is available.
- No production/demo access or writes; the E2E test uses isolated synthetic data.
