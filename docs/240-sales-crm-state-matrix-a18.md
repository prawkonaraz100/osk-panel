# Sales CRM A18 — UI state and record-isolation closure

## Scope

Close A18 from `docs/sales-crm-release-audit.md` without enabling CRM for any OSK and without external messaging providers.

## Acceptance matrix

For the lead list, lead detail, task workspace, duplicate-candidate panel, contact history, contact queue and report, verify and implement distinct states for:
- initial loading and refresh loading;
- successful empty result versus successful populated result;
- request failure with a retry that repeats only the failed read;
- permission denial (403) with no misleading empty state;
- expired session (401) with an explicit re-authentication message and no automatic write retry.

For mutations, distinguish a confirmed successful write from a successful write followed by a failed projection refresh. Never repeat the write merely to retry a read.

## Record isolation

- Reset task drafts, selected task/assignee and duplicate decisions when the selected lead changes.
- A retry must retain only the current record's safe read context and must not carry a previous lead's draft, task, duplicate decision or stale detail.
- Ignore late responses from prior record IDs using request sequence guards.

## Verification

- Add focused component/browser coverage for empty, loading, 403, 401, retry, stale projection after successful mutation, and switching between records while requests are pending.
- `sales CRM ignores a late consent projection from a previously selected lead` delays the first lead's consent response until the second lead is selected and verifies that the late response cannot overwrite the second lead's projection.
- Keep existing tenant, permission, audit, API contract, Pint, PHPStan, frontend and browser gates unchanged.
- No SMS, e-mail, push, paid provider, production/demo deployment or CRM release. No OSK auto-activation.

## Related traceability

A17 OSK IANA timezone work is merged on main in #358. A18 keeps existing permissions and API contracts unchanged while closing UI state and cross-record response isolation.
